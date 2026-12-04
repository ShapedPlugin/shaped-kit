#!/usr/bin/env bash
#
# Uploads a release to the feed host. Used by .github/workflows/release.yml.
#
# Usage:
#   tools/release-deploy.sh probe  <version>   Dry run: fails unless the folder is the feed (catalog.json and
#                                              releases/); reports whether the version's zip is there.
#   tools/release-deploy.sh check  <version>   The probe, and fails when the version is already released: its zip
#                                              is on the feed and the current catalog (release-work/catalog.previous.json,
#                                              verified by the workflow) lists it. A zip no catalog lists was left by an
#                                              unfinished run and is replaced, so a failed release can be run again.
#   tools/release-deploy.sh upload <version>   Uploads the zip, then catalog.json.sig and catalog.json, from release-work/.
#
# Method: RELEASE_DEPLOY_METHOD = ftp (default) or sftp.
#
# ftp  - FTP over explicit TLS (FTPS). The certificate is always verified, so RELEASE_FTP_HOST must be the
#        name on the server's certificate (on shared hosting often the server's own name, not the site's).
#        RELEASE_FTP_HOST, RELEASE_FTP_USER, RELEASE_FTP_PASSWORD, RELEASE_FTP_PATH (relative to the FTP login
#        folder, for example api/shaped-kit/v1), optional RELEASE_FTP_PORT (21).
#        The password goes to curl through a 0600 netrc file, never on the command line.
# sftp - SSH key login with a pinned host key.
#        RELEASE_SFTP_HOST, RELEASE_SFTP_USER, RELEASE_SFTP_PATH, RELEASE_SFTP_KNOWN_HOSTS,
#        RELEASE_SFTP_PRIVATE_KEY, optional RELEASE_SFTP_PORT (22).
#
# Every file is uploaded under a .part name and renamed when complete, so the feed never serves a half-written
# file. The zip goes first; the signature and catalog are renamed one right after the other at the end.

set -euo pipefail

action="${1:-}"
version="${2:-}"
method="${RELEASE_DEPLOY_METHOD:-ftp}"
work="release-work"
zip="shaped-kit-${version}.zip"

fail() {
	echo "::error::$*" >&2
	exit 1
}

[[ "$action" == "probe" || "$action" == "check" || "$action" == "upload" ]] || fail "Usage: tools/release-deploy.sh <probe|check|upload> <version>"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "Not a stable version: ${version}"

need() {
	local name
	for name in "$@"; do
		[[ -n "${!name:-}" ]] || fail "Missing secret or variable: ${name} (method ${method})"
	done
}

# Called when releases/<zip> is already on the feed. Ends the script: success when the run may go on.
zip_exists() {
	local where="$1" listed
	if [[ "$action" == "probe" ]]; then
		echo "${where} is on the feed."
		exit 0
	fi

	[[ -r "${work}/catalog.previous.json" ]] || fail "${where} already exists and there is no verified current catalog to compare with."
	listed="$(php -r '$c = json_decode( (string) file_get_contents( $argv[1] ), true ); foreach ( (array) ( $c["products"] ?? array() ) as $p ) { if ( is_array( $p ) && "shaped-kit" === ( $p["slug"] ?? "" ) ) { echo (string) ( $p["stable_version"] ?? "" ); } }' "${work}/catalog.previous.json")"
	if [[ "$listed" == "$version" ]]; then
		fail "${where} already exists and the live catalog lists ${version}: this version is released. Releases are never overwritten."
	fi

	echo "::warning::${where} is on the feed but the live catalog lists '${listed}', not ${version}: it was left by an unfinished run and will be replaced."
	exit 0
}

cleanup() {
	rm -f "${work}/ftp.netrc" "${work}/deploy.key" "${work}/known_hosts"
}
trap cleanup EXIT

umask 077

case "$method" in
	ftp)
		need RELEASE_FTP_HOST RELEASE_FTP_USER RELEASE_FTP_PASSWORD RELEASE_FTP_PATH
		[[ "$RELEASE_FTP_USER$RELEASE_FTP_PASSWORD" != *[[:space:]]* ]] || fail "FTP user or password contains whitespace, which a netrc file cannot carry."
		printf 'machine %s login %s password %s\n' "$RELEASE_FTP_HOST" "$RELEASE_FTP_USER" "$RELEASE_FTP_PASSWORD" > "${work}/ftp.netrc"

		path="${RELEASE_FTP_PATH#/}"
		path="${path%/}"
		# A pasted secret often carries a newline or a space, which makes an invalid URL (curl exit 3).
		for name in RELEASE_FTP_HOST RELEASE_FTP_PATH RELEASE_FTP_PORT; do
			value="${!name:-}"
			[[ "$value" != *[[:space:]]* ]] || fail "${name} contains a space or line break (${#value} characters); set it again without it."
		done
		[[ -z "${RELEASE_FTP_PORT:-}" || "$RELEASE_FTP_PORT" =~ ^[0-9]+$ ]] || fail "RELEASE_FTP_PORT must be a number."
		[[ "$RELEASE_FTP_HOST" =~ ^[A-Za-z0-9.-]+$ ]] || fail "RELEASE_FTP_HOST must be a bare host name (no ftp://, no path, no port); it is ${#RELEASE_FTP_HOST} characters long."
		base="ftp://${RELEASE_FTP_HOST}:${RELEASE_FTP_PORT:-21}/${path}"
		ftp=(curl --silent --show-error --fail --ssl-reqd --netrc-file "${work}/ftp.netrc" --connect-timeout 30 --max-time 600)

		if [[ "$action" != "upload" ]]; then
			# The folder must be the live feed: it holds catalog.json and releases/. A wrong RELEASE_FTP_PATH
			# stops here, before anything is uploaded.
			if ! top="$("${ftp[@]}" --list-only "${base}/")"; then
				# Show what the account sees where it logs in, so the right RELEASE_FTP_PATH can be read off.
				root="$("${ftp[@]}" --list-only "ftp://${RELEASE_FTP_HOST}:${RELEASE_FTP_PORT:-21}/" 2>/dev/null | tr -d '\r' | tr '\n' ' ')" || root=""
				[[ -n "$root" ]] && echo "The FTP login folder holds: ${root}" >&2
				fail "Could not log in or list '${path}/' over FTPS (check RELEASE_FTP_HOST, USER, PASSWORD, PATH)."
			fi
			top="$(tr -d '\r' <<< "$top")"
			grep -qxF "catalog.json" <<< "$top" && grep -qxF "releases" <<< "$top" \
				|| fail "'${path}/' is not the feed folder: it has no catalog.json and releases/. It holds: $(tr '\n' ' ' <<< "$top")"
			echo "Feed folder found: ${path}/ holds catalog.json and releases/."

			# List the releases folder and look for the exact name: a missing file and a refused login give
			# different answers here, unlike a size probe.
			listing="$("${ftp[@]}" --list-only "${base}/releases/")" || fail "Could not list ${path}/releases/ over FTPS."
			if grep -qxF "$zip" <<< "$(tr -d '\r' <<< "$listing")"; then
				zip_exists "${path}/releases/${zip}"
			fi
			echo "No ${zip} on the feed yet."
			exit 0
		fi

		"${ftp[@]}" --ftp-create-dirs -T "${work}/${zip}" "${base}/releases/${zip}.part" \
			-Q "-RNFR ${zip}.part" -Q "-RNTO ${zip}"
		"${ftp[@]}" -T "${work}/catalog.json.sig" "${base}/catalog.json.sig.part"
		"${ftp[@]}" -T "${work}/catalog.json" "${base}/catalog.json.part" \
			-Q "-RNFR catalog.json.sig.part" -Q "-RNTO catalog.json.sig" \
			-Q "-RNFR catalog.json.part" -Q "-RNTO catalog.json"
		;;

	sftp)
		need RELEASE_SFTP_HOST RELEASE_SFTP_USER RELEASE_SFTP_PATH RELEASE_SFTP_KNOWN_HOSTS RELEASE_SFTP_PRIVATE_KEY
		printf '%s\n' "$RELEASE_SFTP_PRIVATE_KEY" > "${work}/deploy.key"
		printf '%s\n' "$RELEASE_SFTP_KNOWN_HOSTS" > "${work}/known_hosts"

		opts=(-o BatchMode=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=${work}/known_hosts" -i "${work}/deploy.key")
		port="${RELEASE_SFTP_PORT:-22}"
		target="${RELEASE_SFTP_USER}@${RELEASE_SFTP_HOST}"
		remote="${RELEASE_SFTP_PATH%/}"
		q() { printf '%q' "$1"; }

		if [[ "$action" != "upload" ]]; then
			ssh "${opts[@]}" -p "$port" "$target" "test -f $(q "${remote}/catalog.json") && test -d $(q "${remote}/releases")" \
				|| fail "'${remote}/' is not the feed folder (no catalog.json and releases/), or the host could not be reached."
			if ssh "${opts[@]}" -p "$port" "$target" "test -e $(q "${remote}/releases/${zip}")"; then
				zip_exists "${remote}/releases/${zip}"
			fi
			echo "No ${zip} on the feed yet."
			exit 0
		fi

		scp "${opts[@]}" -P "$port" "${work}/${zip}" "${target}:${remote}/releases/${zip}.part"
		scp "${opts[@]}" -P "$port" "${work}/catalog.json.sig" "${target}:${remote}/catalog.json.sig.part"
		scp "${opts[@]}" -P "$port" "${work}/catalog.json" "${target}:${remote}/catalog.json.part"
		ssh "${opts[@]}" -p "$port" "$target" \
			"mv -f $(q "${remote}/releases/${zip}.part") $(q "${remote}/releases/${zip}") && mv -f $(q "${remote}/catalog.json.sig.part") $(q "${remote}/catalog.json.sig") && mv -f $(q "${remote}/catalog.json.part") $(q "${remote}/catalog.json")"
		;;

	*)
		fail "RELEASE_DEPLOY_METHOD must be ftp or sftp, not: ${method}"
		;;
esac

echo "Uploaded ${zip}, catalog.json.sig and catalog.json (${method})."
