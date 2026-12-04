# Shaped Kit Release Automation Plan

## Objective

Automate Shaped Kit releases so that creating a version tag such as `v1.0.1` builds, verifies, signs, and publishes the update package consumed by already-installed WordPress sites.

The public GitHub repository remains the source repository. GitHub `main` merges alone do not update customer sites; a tagged release must publish an immutable package and a trusted catalog entry.

## Target release flow

```text
Create and approve tag v1.0.1
        ↓
GitHub Actions checks out the tag
        ↓
Builds and tests Shaped Kit
        ↓
Creates shaped-kit-1.0.1.zip
        ↓
Calculates the ZIP SHA-256
        ↓
Updates catalog.json
        ↓
Signs catalog.json with the production Ed25519 key
        ↓
Verifies the signature and package hash
        ↓
Uploads the ZIP, signature, and catalog
        ↓
Installed WordPress sites detect the update
```

## Current state

Live since 1.0.2 (2026-12-04); 1.0.3 was the first release cut entirely by the steps below. Pushing a stable
`vX.Y.Z` tag runs `.github/workflows/release.yml`, which tests, builds, signs and publishes the release to the feed
at `CatalogData::API_BASE` (`https://mahbubs.thdevs.com/api/shaped-kit/v1` until the production host is chosen).
Installed sites update from that feed through `src/Store/SelfUpdater.php`. All variables and secrets are
configured; the sections from "Phase 1" on record how they were set up.

## Releasing a new version (developer runbook)

Follow these steps for every release. A release is one stable version number, one tag and one workflow run. Nothing
is uploaded by hand.

### At a glance

```text
1. Branch, bump the version in four files, commit "chore(release): prepare X.Y.Z"
2. Run the local gate
3. Open a PR, wait for CI, merge (merge commit)
4. Tag vX.Y.Z on the merge commit and push the tag
5. Watch the "Release Shaped Kit" workflow
6. Verify the live feed
```

### Before you start

- **Pick the version.** Semantic versioning, stable only: `1.0.4`, `1.1.0`, `2.0.0`. Pre-release tags
  (`v1.1.0-beta.1`) are refused by the workflow and the tools, because the catalog has one stable channel and a
  pre-release would be offered to every site as a normal update (PRD §19 E248). Betas go through a product's
  `beta_version`, not this workflow.
- **The version must be higher than the live one.** Sites compare versions; a lower or equal number is never
  offered. Check the live version with:

  ```bash
  curl -s https://mahbubs.thdevs.com/api/shaped-kit/v1/catalog.json | grep -A6 '"shaped-kit"' | grep stable_version
  ```

- **`main` holds exactly what should ship**, and its CI is green.
- **Nothing to set up.** The repository already has the variables `RELEASE_BASE_URL` and `RELEASE_CATALOG_URL` and
  the secrets `CATALOG_SIGNING_PRIVATE_KEY` and `RELEASE_FTP_HOST`, `_USER`, `_PASSWORD`, `_PATH`. If you are unsure
  they still work, run the dry run first (see "Dry run" below).

### Step 1: bump the version

The workflow refuses to run unless the tag, the plugin header, `SHAPED_KIT_VERSION` and `package.json` all say the
same version.

```bash
git checkout main && git pull --ff-only
git checkout -b chore/release-X.Y.Z

# package.json and package-lock.json (only the project's own two entries change)
npm version X.Y.Z --no-git-tag-version

# shaped-kit.php: the header line and the constant
sed -i '' 's/^ \* Version:           .*/ * Version:           X.Y.Z/' shaped-kit.php            # macOS sed; on Linux drop ''
sed -i '' "s/define( 'SHAPED_KIT_VERSION', '[^']*' );/define( 'SHAPED_KIT_VERSION', 'X.Y.Z' );/" shaped-kit.php
```

Then update the status line near the top of `README.md` (version and release link). Check the four files:

```bash
git diff --stat     # README.md, package-lock.json, package.json, shaped-kit.php, nothing else
git diff package-lock.json | grep '^[-+]'    # exactly two "version" lines change
```

The lock file has many `"version"` lines; the ones that belong to dependencies must not change. `npm version` only
touches the project's own entries; never search and replace the lock file.

Commit with the message `chore(release): prepare X.Y.Z`. No other change goes into this commit.

### Step 2: run the local gate

```bash
composer lint
composer test:scripts
composer test:unit
npm run test:js
npm run package        # builds, zips and verifies shaped-kit.zip against the allow/denylist
```

Run the same check the workflow runs first, so a mismatch fails here and not after the tag is pushed:

```bash
v=X.Y.Z
h="$(sed -n 's/^ \* Version: *//p' shaped-kit.php | head -n 1)"
c="$(sed -n "s/.*SHAPED_KIT_VERSION'.*, '\([^']*\)'.*/\1/p" shaped-kit.php)"
p="$(node -p "require('./package.json').version")"
[ "$v" = "$h" ] && [ "$v" = "$c" ] && [ "$v" = "$p" ] && echo "versions match"
```

### Step 3: pull request and merge

```bash
git push -u origin chore/release-X.Y.Z
gh pr create --base main --title "Release X.Y.Z" --body "Version X.Y.Z. Ships: <what changed since the last release>."
gh pr checks <number> --watch
```

All CI jobs must pass. Merge with a merge commit (`gh pr merge <number> --merge`, or the button) and note the merge
commit's full SHA (`gh pr view <number> --json mergeCommit --jq .mergeCommit.oid`).

Merging does not release anything. Only the tag does.

### Step 4: tag the merge commit

```bash
git checkout main && git pull --ff-only
git rev-parse HEAD                      # must be the merge commit from step 3
grep -n "Version:" shaped-kit.php       # must say X.Y.Z
git tag vX.Y.Z <merge-commit-sha>
git push origin vX.Y.Z
```

The tag is public and starts the release at once. Never move or reuse a tag: if a release must change, release the
next version.

### Step 5: watch the workflow

```bash
id=$(gh run list --workflow release.yml --event push --limit 1 --json databaseId --jq '.[0].databaseId')
gh run watch "$id"
```

Or open **Actions → Release Shaped Kit** on GitHub. The run takes about five minutes. It runs these steps in order,
and stops at the first failure:

| Step | What it does |
|---|---|
| Validate tag and plugin versions | Tag is a stable `vX.Y.Z` and matches the header, the constant and `package.json` |
| Lint, unit, integration (single and multisite), Jest | The same suites as CI |
| Build and verify the package | `npm run package`, renamed to `shaped-kit-X.Y.Z.zip`, SHA-256 taken |
| Download and verify the current catalog | The live `catalog.json` must carry a valid signature from a key pinned in `CatalogData` (E245); a missing catalog stops the run (E253) |
| Build the next catalog | `tools/build-release-catalog.php`: serial + 1, the Kit entry set to X.Y.Z with the zip's SHA-256 and download address, `expires_at` 180 days ahead (E246), checked by the plugin's own validator |
| Sign and verify the catalog | Signs with `CATALOG_SIGNING_PRIVATE_KEY`, then `tools/verify-release.php` checks it against the pinned keys of the tagged code (E247) |
| Confirm the versioned package does not already exist | `tools/release-deploy.sh check`: the FTP folder must be the feed; a zip of this version that the live catalog already lists stops the run (E252) |
| Upload package, signature, and catalog | FTPS, certificate verified; each file uploaded as `.part` and renamed when complete; zip first, catalog last |
| Smoke-test the public feed | Downloads the live catalog, signature and zip past any cache and verifies them again |
| Create the GitHub release | Release `vX.Y.Z` with `shaped-kit-X.Y.Z.zip` and `package.sha256`, notes generated from the merged PRs |

The signing key and FTP credentials only exist inside the run, in files removed when their step ends.

### Step 6: verify the live feed

```bash
B=https://mahbubs.thdevs.com/api/shaped-kit/v1
mkdir -p /tmp/kit-check && cd /tmp/kit-check
curl -sf "$B/catalog.json" -o catalog.json
curl -sf "$B/catalog.json.sig" -o catalog.json.sig
curl -sf "$B/releases/shaped-kit-X.Y.Z.zip" -o kit.zip
php <path to shaped-kit>/tools/verify-release.php catalog.json catalog.json.sig kit.zip X.Y.Z
gh release view vX.Y.Z
```

Expected: "Release signature is valid (serial N, …)" with N one higher than before, "Release package hash is valid",
and a GitHub release that is not marked pre-release.

### How installed sites get the update

- The Kit keeps a verified catalog for up to 12 hours, and WordPress checks for updates about twice a day, so
  "There is a new version of Shaped Kit available" appears on the Plugins screen within about 12 hours.
- **Check for update** on the Shaped Kit row of the Plugins screen fetches the catalog at once.
- **Update now** downloads only the address in the signed catalog and checks its SHA-256 before WordPress unpacks
  it. A mismatch is refused and the installed plugin stays as it was.
- Auto-updates, when the site owner turned them on, use the same path.

### Dry run

To test the FTP login and folder without building or uploading anything: **Actions → Release Shaped Kit → Run
workflow** (or `gh workflow run release.yml --ref main`). Its only job, "Check the feed folder (dry run)", logs in
and confirms the folder holds `catalog.json` and `releases/`. It also runs on every pull request that changes the
workflow or `tools/release-deploy.sh`.

### When the workflow fails

Read the first `##[error]` line of the failed step. A failure before "Upload package, signature, and catalog"
changed nothing on the feed: fix the cause and rerun (**Re-run all jobs**, or `gh run rerun <id>`). The table lists
the failures seen so far.

| Failed step | Message | Cause and fix |
|---|---|---|
| Validate tag and plugin versions | `test` fails, or "not a stable vX.Y.Z release" | Version files disagree with the tag, or a pre-release tag. Delete the tag (`git push origin :refs/tags/vX.Y.Z`, `git tag -d vX.Y.Z`; nothing was published), fix the files through a PR, tag again |
| Download and verify the current catalog | "No catalog at …" | The feed has no catalog. Never start a new one: copy the current signed `catalog.json` and `.sig` there first (E244, E253) |
| Download and verify the current catalog | "Catalog signature is not valid under any key pinned in CatalogData" | The live catalog was edited on the server, or the pinned key changed without the transition below. Restore the last signed catalog and signature; never edit `catalog.json` by hand |
| Build the next catalog | "Package URL must be HTTPS on an allowlisted host" | `RELEASE_BASE_URL` points to a host missing from `PackageVerifier::ALLOWED_HOSTS` |
| Sign and verify the catalog | "Catalog signature is not valid …" | `CATALOG_SIGNING_PRIVATE_KEY` does not match `CatalogData::PUBLIC_KEY_BASE64` |
| Confirm … / Upload … | "contains a space or line break", "must be a bare host name" | A secret was pasted with extra characters. Set it again with `gh secret set NAME --body 'value'` |
| Confirm … / Upload … | "Could not log in or list …", followed by "The FTP login folder holds: …" | Wrong user, password or path. `RELEASE_FTP_PATH` is relative to the FTP login folder the message lists (currently `api/shaped-kit/v1`). `RELEASE_FTP_HOST` must be the name on the server's TLS certificate |
| Confirm the versioned package does not already exist | "already exists and the live catalog lists X.Y.Z" | This version is already released. Release the next version instead |
| Confirm the versioned package does not already exist | warning "left by an unfinished run and will be replaced" | Not an error: an earlier run uploaded the zip but not the catalog. The run continues |
| Smoke-test the public feed | any | The files are live. Run step 6 by hand. If they verify, finish with the step below; if not, release the next version with a fix |
| Create the GitHub release | any | The feed is already updated; a rerun would stop at "already released". Create the release by hand from the live zip: `curl -sfo shaped-kit-X.Y.Z.zip <feed>/releases/shaped-kit-X.Y.Z.zip`, `sha256sum shaped-kit-X.Y.Z.zip \| cut -c1-64 > package.sha256`, `gh release create vX.Y.Z shaped-kit-X.Y.Z.zip package.sha256 --verify-tag --generate-notes` |

### Rules

- Never upload, edit or delete feed files by hand. A changed `catalog.json` no longer matches its signature and every
  site falls back to the bundled catalog. A deleted zip breaks updates for sites that already read the catalog.
- Never lower the catalog serial or start a new catalog. Sites refuse a serial below the highest they have seen.
- Never move, reuse or delete a pushed release tag. Release the next version instead.
- Never commit a private key, and never put one in an issue, a PR or a chat. GitHub secrets cannot be read back,
  so keep the offline copy of the signing key in a password manager.
- Never type the FTP password into a terminal command. Set `RELEASE_FTP_PASSWORD` in the GitHub web UI.

### Rotating the signing key

Installed sites trust only the keys pinned in the version they run, and every release checks the current catalog
against the keys pinned in the tagged code. A planned rotation therefore takes three releases, and nothing on the
feed is edited by hand:

1. **Announce the new key.** Generate a pair (`php tools/sign-catalog.php keygen`). Put the new public key in
   `CatalogData::NEXT_PUBLIC_KEY_BASE64` and release as usual. This release is still signed with the old key; sites
   that install it trust both keys.
2. **Switch the signer.** When most sites run that release, swap the two constants (new key in
   `PUBLIC_KEY_BASE64`, old key in `NEXT_PUBLIC_KEY_BASE64`), replace the `CATALOG_SIGNING_PRIVATE_KEY` secret with
   the new private key, and release. The current catalog, signed with the old key, still passes the check because
   the old key is still pinned; the new catalog is signed with the new key.
3. **Retire the old key.** In the next release, clear `NEXT_PUBLIC_KEY_BASE64`.

Sites that skip the first release cannot read catalogs signed with the new key and stay on their version until they
are updated by hand (upload the release zip, "Replace current with uploaded").

**If the private key leaks**, rotate at once: pin a new key, re-sign the current `catalog.json` bytes with it
(`php tools/sign-catalog.php sign catalog.json new.key catalog.json.sig`) and replace only `catalog.json.sig` on the
feed, set the new secret, and release. Sites that trust only the leaked key need the manual update above. This is
what happened on 2026-12-04, before any release trusted the leaked key (PRD §19 E255).

### Moving the feed to another host

Sites learn about a new host only from a release they read on the old one, so the order matters:

1. Change `CatalogData::API_BASE` to the new host and add the host to `PackageVerifier::ALLOWED_HOSTS` (keep the old
   host there for now).
2. Release that version **to the old feed**: leave `RELEASE_BASE_URL`, `RELEASE_CATALOG_URL` and the FTP secrets as
   they are.
3. Right after the run, copy the old feed's `catalog.json`, `catalog.json.sig` and `releases/` to the new host, so
   the serial continues (sites refuse a lower serial, E244) and updated sites find a catalog there.
4. Point `RELEASE_BASE_URL`, `RELEASE_CATALOG_URL` and the FTP secrets at the new host and run the dry run. From now
   on releases go to the new host.
5. Keep the old feed unchanged until the sites you care about run the release from step 2; old versions read only the
   old host. Then delete it, and remove the old host from `ALLOWED_HOSTS` in a later release.

## Phase 1: Production infrastructure setup

### Deployment Configuration Reference

This section records the values and credential types needed for the current demo feed at
`mahbubs.thdevs.com`. URLs and public keys are safe configuration values. Private keys and passwords must stay in
GitHub Actions secrets and must never be committed to this repository or written into this document.

### Public feed variables

Configure these as GitHub Actions **Variables** or environment-level variables:

```text
RELEASE_BASE_URL=https://mahbubs.thdevs.com/api/shaped-kit/v1/releases
RELEASE_CATALOG_URL=https://mahbubs.thdevs.com/api/shaped-kit/v1/catalog.json
```

`RELEASE_CATALOG_URL` must equal `CatalogData::API_BASE . '/catalog.json'` and the host of `RELEASE_BASE_URL` must be
in `PackageVerifier::ALLOWED_HOSTS`; `tools/build-release-catalog.php` refuses any other package host (PRD §19 E249).

There is no public-key variable. The release tools trust only the keys pinned in `CatalogData`
(`PUBLIC_KEY_BASE64`, `NEXT_PUBLIC_KEY_BASE64`) of the commit being released, so CI can never pass a catalog the
installed sites would refuse (E247). The current pinned key is `xCN2GB/H3s8twnMZFAL8hNQG14S2iiSNg9kABXoW+xI=` (rotated 2026-12-04; the earlier demo key was exposed and is no longer trusted).

The workflow also verifies the downloaded current catalog against that pinned key before building on it (E245),
renews `expires_at` to 180 days ahead (E246), and publishes only stable `vX.Y.Z` tags (E248).

**Moving the feed to another host** (for example `api.shapedplugin.com` in production): copy the live signed
`catalog.json` and `.sig` to the new host first, change `CatalogData::API_BASE` and `PackageVerifier::ALLOWED_HOSTS`
together, then release. Sites refuse a catalog whose serial is below the highest they have seen, so a new feed must
continue the old serial, never restart it (E244).

When the signing key is rotated, update this public key in the Kit release before publishing a catalog signed by the
new private key. Existing installations continue trusting the old key until they receive that release.

### Catalog signing secret

Configure this as the protected GitHub Actions secret:

```text
CATALOG_SIGNING_PRIVATE_KEY=<base64 Ed25519 private key matching CatalogData::PUBLIC_KEY_BASE64>
```

This is the private key used by `tools/sign-catalog.php`. It is not:

- `catalog.json`;
- `catalog.json.sig`;
- the public key; or
- an FTP/SFTP login key.

The `.sig` file is generated output. The workflow signs the exact catalog bytes, verifies the signature, and then
publishes the signature beside the catalog. A catalog edit after signing invalidates the signature.

The demo key exposed during setup was replaced on 2026-12-04, before any release that trusts a catalog key
(1.0.1 shipped with the Store off and a placeholder key). To rotate again, generate a pair with:

```bash
php tools/sign-catalog.php keygen
```

Put the new public key in the next Kit release and save only the new private key in the protected GitHub secret.

### Upload method

`tools/release-deploy.sh` uploads the release. The repository variable `RELEASE_DEPLOY_METHOD` picks the method:
`ftp` (the default when the variable is not set) or `sftp`. Both upload every file under a `.part` name and rename
it when complete, so the feed never serves a half-written file. A `releases/shaped-kit-<version>.zip` that the live
catalog already lists is never overwritten; one no catalog lists was left by an unfinished run and is replaced, so a
failed release can simply be run again (E252).

**Dry run:** the `check-feed` job logs in and checks the folder (`tools/release-deploy.sh probe`) without building or
uploading. Run it from the Actions tab (Release Shaped Kit → Run workflow); it also runs on pull requests that change
the workflow or the deploy script.

### FTP deployment values (current method)

FTP runs over explicit TLS (FTPS). The server certificate is always verified, and the release never falls back to
plain FTP, because plain FTP would send the password in clear text. Repository or `production` environment
**Secrets**:

```text
RELEASE_FTP_HOST=<the host name on the FTP server's TLS certificate>
RELEASE_FTP_PORT=21
RELEASE_FTP_USER=<FTP account user name>
RELEASE_FTP_PASSWORD=<FTP account password>
RELEASE_FTP_PATH=<feed folder relative to the FTP login folder, for example api/shaped-kit/v1>
```

`RELEASE_FTP_HOST` must be the name the certificate is issued to. On shared hosting that is often the server's own
name, not the site's FTP alias: checked 2026-12-04, the site's FTP alias fails verification (curl exit 60) while
the server's certificate name passes TLS and reaches the login. Find the name with:

```bash
curl -v --ssl-reqd ftp://<ftp alias>/ 2>&1 | grep subject
```

Use a dedicated FTP account limited to the feed folder if the host allows it. The password reaches curl through a
temporary `0600` netrc file, never the command line, and the file is removed when the step ends. A password or user
name containing whitespace is refused (netrc cannot carry it).

### SFTP deployment values (option)

Set the variable `RELEASE_DEPLOY_METHOD=sftp` to upload over SSH instead:

```text
RELEASE_SFTP_HOST=<SSH host>
RELEASE_SFTP_PORT=22
RELEASE_SFTP_USER=<hosting SSH/SFTP username>
RELEASE_SFTP_PATH=<remote feed directory>
RELEASE_SFTP_PRIVATE_KEY=<SSH private key for the deployment account>
RELEASE_SFTP_KNOWN_HOSTS=<verified SSH host key line>
```

The username shown in the hosting panel may be an FTP-only username and may not work with SSH/SFTP. Confirm that the
hosting account has SSH access and that its public key is installed in the account's authorized keys.

Do not use the catalog signing private key as the SFTP private key.

### Creating the SFTP deployment key

Use a dedicated deployment key for GitHub Actions. Do not reuse the catalog signing key.

Recommended options:

1. Generate an Ed25519 key with `ssh-keygen`; or
2. Generate an Ed25519 key with PuTTYgen and export the private key in OpenSSH format before adding it to GitHub
   Actions.

Install the matching public key in the hosting account's SSH authorized keys. Store the OpenSSH private key as the
`RELEASE_SFTP_PRIVATE_KEY` GitHub secret. The private key must never be committed to the repository or added to the
GitHub repository's source files.

The GitHub account's **SSH and GPG keys** page is normally for authenticating Git operations against GitHub. A key
listed there does not automatically grant access to the hosting server. It can be used for deployment only when all of
the following are true:

- the matching private key is available to the GitHub Actions job;
- the matching public key is installed on the hosting server; and
- the key is dedicated and authorized for the release account.

Using a dedicated deployment key is preferred over reusing a personal GitHub key. PuTTY `.ppk` files are not the
format expected by the workflow's `ssh` and `scp` commands; export or convert the key to OpenSSH format first.

This key setup applies only to the SFTP option. The default FTP method (FTPS on port 21) uses the `RELEASE_FTP_*`
password secrets instead; SSH keys do not authenticate FTP.

#### macOS key generation

PuTTYgen is not built into macOS. Use the macOS Terminal and the built-in OpenSSH tools instead:

```bash
ssh-keygen -t ed25519 -C "shaped-kit-release"
```

When prompted, save the key as:

```text
~/.ssh/shaped-kit-release
```

This creates:

```text
~/.ssh/shaped-kit-release       # private key; keep secret
~/.ssh/shaped-kit-release.pub   # public key; install on the hosting server
```

Install the `.pub` contents in the hosting account's SSH authorized keys. Copy the contents of the private key file
into the GitHub Actions `RELEASE_SFTP_PRIVATE_KEY` secret. Do not upload the private key to GitHub as a repository
file, commit it, or paste it into this plan.

### Complete GitHub Actions configuration

Create the configuration in the repository's **Settings → Secrets and variables → Actions** page. Prefer an
environment named `production` with required reviewers for the release workflow.

Repository or `production` environment **Variables**:

```text
RELEASE_BASE_URL=https://mahbubs.thdevs.com/api/shaped-kit/v1/releases
RELEASE_CATALOG_URL=https://mahbubs.thdevs.com/api/shaped-kit/v1/catalog.json
```

The trusted public key is not a variable: it is read from `CatalogData` in the released commit.

Repository or `production` environment **Secrets**:

```text
CATALOG_SIGNING_PRIVATE_KEY=<base64 private key matching CatalogData::PUBLIC_KEY_BASE64>
RELEASE_FTP_HOST, RELEASE_FTP_PORT, RELEASE_FTP_USER, RELEASE_FTP_PASSWORD, RELEASE_FTP_PATH   (ftp, default)
RELEASE_SFTP_HOST, RELEASE_SFTP_PORT, RELEASE_SFTP_USER, RELEASE_SFTP_PATH,
RELEASE_SFTP_PRIVATE_KEY, RELEASE_SFTP_KNOWN_HOSTS                                          (sftp option)
```

The two key pairs have different purposes:

| Credential | Used for | Where it belongs |
|---|---|---|
| Catalog signing private/public key | Signing and verifying `catalog.json` | Private key in Actions secret; public key in the Kit and Actions variable |
| SFTP deployment private/public key | Uploading ZIP/catalog files to the hosting server | Private key in Actions secret; public key in hosting SSH authorized keys |

The GitHub account's SSH key page is not a replacement for the hosting server's authorized-key configuration. A
GitHub key can be used only if its matching private key is available to Actions and the same public key is installed
on the hosting server. A dedicated deployment key is safer.

For `RELEASE_SFTP_KNOWN_HOSTS`, retrieve candidate host keys with:

```bash
ssh-keyscan -p 22 <SSH host>
```

Verify the fingerprint with the hosting provider before saving the result as a secret. The workflow uses strict host
checking and should stop if the server identity changes.

### Finding the remote path

`RELEASE_SFTP_PATH` must be the directory whose contents are arranged like this:

```text
<RELEASE_SFTP_PATH>/catalog.json
<RELEASE_SFTP_PATH>/catalog.json.sig
<RELEASE_SFTP_PATH>/releases/shaped-kit-1.0.2.zip
```

Find the path in the hosting file manager or with the SFTP client. A common layout is
`/home/<account>/public_html/api/shaped-kit/v1`, but this value is host-specific and must not be guessed.

### Finding and verifying known hosts

Obtain the SSH host key from a trusted hosting source, then save the verified line as the
`RELEASE_SFTP_KNOWN_HOSTS` secret. The command below retrieves candidates but does not independently prove their
identity:

```bash
ssh-keyscan -p 22 <SSH host>
```

Compare the fingerprint with the hosting provider before using it. The workflow uses strict host-key checking so a
changed or untrusted server key stops the release rather than uploading packages to an unknown host.

### GitHub configuration checklist

Variables:

```text
RELEASE_BASE_URL
RELEASE_CATALOG_URL
RELEASE_DEPLOY_METHOD   (optional: ftp, the default, or sftp)
```

Secrets:

```text
CATALOG_SIGNING_PRIVATE_KEY

# ftp (default)
RELEASE_FTP_HOST
RELEASE_FTP_PORT        (optional, 21)
RELEASE_FTP_USER
RELEASE_FTP_PASSWORD
RELEASE_FTP_PATH

# sftp (only with RELEASE_DEPLOY_METHOD=sftp)
RELEASE_SFTP_HOST
RELEASE_SFTP_PORT       (optional, 22)
RELEASE_SFTP_USER
RELEASE_SFTP_PATH
RELEASE_SFTP_PRIVATE_KEY
RELEASE_SFTP_KNOWN_HOSTS
```

Before enabling the workflow, verify that the account can upload a test file to the release directory, that the
versioned ZIP directory already exists, and that the public URLs return the same bytes after upload. The workflow
uploads the immutable ZIP first, then the signature and the catalog, each under a `.part` name renamed when complete.

### 1. Select the deployment transport

Choose one secure deployment method for the release workflow:

- FTPS account restricted to the feed folder (current, `RELEASE_DEPLOY_METHOD=ftp`).
- Restricted SFTP/SSH deployment account (`RELEASE_DEPLOY_METHOD=sftp`).
- Authenticated upload API.
- Object storage or CDN deployment with a short-lived token.

The account must be restricted to the Shaped Kit release directory and must not expose unrelated server credentials.

### 2. Create the production signing key

Generate an Ed25519 key pair with `tools/sign-catalog.php`.

- Store the private key only in a protected GitHub Actions production secret.
- Store the public key in `src/Store/CatalogData.php`.
- Never commit the private key.
- Never print the private key in workflow logs or artifacts.

GitHub Actions should use a protected `production` environment with required approval before publishing.

### 3. Confirm production endpoints

The release infrastructure must provide:

```text
https://api.shapedplugin.com/kit/v1/catalog.json
https://api.shapedplugin.com/kit/v1/catalog.json.sig
https://api.shapedplugin.com/kit/v1/releases/shaped-kit-<version>.zip
```

The package host must be present in `PackageVerifier::ALLOWED_HOSTS`.

## Phase 2: Create the release workflow

Add a dedicated workflow:

```text
.github/workflows/release.yml
```

It must run only for semantic version tags:

```yaml
on:
  push:
    tags:
      - 'v*.*.*'
```

The workflow should not publish from arbitrary pushes to `main` or pull requests.

### Required release steps

1. Check out the exact tag commit.
2. Extract the version from the tag.
3. Confirm the tag version matches:
   - The plugin header version in `shaped-kit.php`.
   - `SHAPED_KIT_VERSION` in `shaped-kit.php`.
4. Install the isolated PHP and Node toolchains.
5. Run the required validation suites:

```bash
composer lint
composer test
npm run test:js
npm run package
npm run package:verify
```

6. Identify the generated package and rename it to:

```text
shaped-kit-<version>.zip
```

7. Calculate its SHA-256 checksum.
8. Create a GitHub release containing the ZIP and checksum as downloadable artifacts.

If any validation step fails, publishing must stop.

## Phase 3: Generate the catalog entry

The workflow must generate the remote catalog entry from the release version and package hash rather than accepting manually typed values.

The Shaped Kit entry should contain:

```json
{
  "slug": "shaped-kit",
  "stable_version": "1.0.1",
  "stable_sha256": "64-character-sha256-value",
  "package_url": "https://api.shapedplugin.com/kit/v1/releases/shaped-kit-1.0.1.zip"
}
```

The catalog process must:

- Increase the catalog serial number.
- Preserve all other product entries.
- Validate the catalog schema.
- Use an immutable versioned package URL.
- Reject an existing version or an invalid version.
- Sign the exact bytes that will be published.

A small release helper such as `tools/build-release-catalog.php` may be added to perform this deterministic update. It must not contain or access the private signing key directly; the workflow supplies the key securely.

## Phase 4: Sign and verify the catalog

Use the existing signing tool:

```bash
php tools/sign-catalog.php sign catalog.json production-private.key catalog.json.sig
php tools/sign-catalog.php verify catalog.json catalog.json.sig production-public.key
```

The workflow must fail if signature verification fails.

The private key should be supplied through a temporary protected file or environment secret and removed after use. It must not be uploaded as an artifact.

## Phase 5: Publish in a safe order

Publish the files in this order:

1. Upload the immutable versioned ZIP.
2. Verify that the uploaded ZIP returns HTTP 200.
3. Verify the uploaded ZIP hash.
4. Upload the new `catalog.json.sig`.
5. Upload the new `catalog.json` last.
6. Purge or invalidate the CDN cache if required.

The catalog must never point to a package that is not already available. If the hosting system supports atomic deployment, publish the catalog and signature together.

Do not overwrite an existing versioned ZIP.

## Phase 6: Post-release smoke checks

After publishing, the workflow must verify:

```text
GET catalog.json              → HTTP 200
GET catalog.json.sig          → HTTP 200
GET shaped-kit-<version>.zip → HTTP 200
ZIP SHA-256                   → matches catalog
Catalog signature             → valid
Catalog stable_version        → matches the tag
Package URL                   → uses an allowlisted HTTPS host
```

The workflow should also confirm that the catalog contains the expected Shaped Kit update and that no existing product entries were unintentionally changed.

## Phase 7: Enable the production updater

Only after the infrastructure and smoke checks pass:

1. Replace the development public key with the production public key.
2. Replace placeholder package URLs and hashes.
3. Confirm the production host allowlist.
4. Set `StoreGate::LIVE` to `true` in the production release.
5. Publish the first production Kit release through the new workflow.

Until this phase is complete, the Store must remain disabled in normal production environments.

## User update behavior

Once the pipeline is live:

1. WordPress checks its plugin update transient.
2. Shaped Kit injects the newer signed-catalog version into the update list.
3. The administrator sees the update in Plugins → Updates.
4. Clicking Update Now downloads the versioned ZIP.
5. Shaped Kit validates the download host and SHA-256 checksum.
6. WordPress installs the verified package.

This provides automatic update notification. Automatic installation remains controlled by WordPress and requires the administrator to enable WordPress automatic updates for Shaped Kit.

## User-facing explanation

### Message for users

When a new Shaped Kit release is published, your WordPress site checks for plugin updates in the background. If a newer Shaped Kit version is available, WordPress shows an update notification in the dashboard:

```text
Dashboard → Updates
```

The update also appears on the Shaped Kit row under:

```text
Plugins → Installed Plugins
```

The administrator can select **Update Now**. WordPress then downloads the latest Shaped Kit release package, and Shaped Kit verifies the download before WordPress replaces the installed files.

The user does not need to download code manually from GitHub or copy files into the plugins directory.

### What “automatic update” means

There are two separate parts:

1. **Automatic notification:** WordPress discovers the new version and displays the update notice. This is the default behavior once the Shaped Kit release pipeline is live.
2. **Automatic installation:** WordPress installs the update without the administrator clicking **Update Now**. This only happens if the administrator has enabled WordPress automatic updates for Shaped Kit.

By default, Shaped Kit gives the user an update notice and a normal WordPress update action. It does not silently replace plugin files.

### What happens after the user clicks Update Now

```text
WordPress detects a new version
        ↓
Dashboard shows “Update available”
        ↓
Administrator clicks “Update Now”
        ↓
WordPress downloads shaped-kit-<version>.zip
        ↓
Shaped Kit checks the HTTPS host
        ↓
Shaped Kit checks the SHA-256 checksum
        ↓
WordPress installs the verified package
        ↓
The site runs the new Shaped Kit version
```

If the package is unavailable, comes from an unapproved host, or has a different checksum from the signed catalog, the update is refused and the existing installed version remains in place.

## Current implementation versus required release work

### Already implemented in Shaped Kit

The installed plugin already contains the update consumer side:

- Reads the signed remote catalog.
- Falls back to the bundled catalog if the remote catalog is unavailable.
- Compares the installed Shaped Kit version with `stable_version`.
- Adds a newer version to WordPress's `update_plugins` list.
- Supplies plugin update details to WordPress.
- Adds a protected **Check for update** action on the Shaped Kit plugin row.
- Shows update status in the Products & Store dashboard.
- Uses WordPress's normal Update Now flow.
- Restricts the package download to approved HTTPS hosts.
- Verifies the ZIP SHA-256 checksum before extraction.
- Refuses packages without a valid catalog checksum.
- Keeps beta packages out of the normal WordPress update list.

The main implementation is in [src/Store/SelfUpdater.php](../src/Store/SelfUpdater.php), with catalog fetching in [src/Store/CatalogClient.php](../src/Store/CatalogClient.php).

### Publishing side (live since 1.0.2)

`.github/workflows/release.yml` does all of it from a `vX.Y.Z` tag: builds the release ZIP, uploads it to the feed,
writes the matching catalog version and SHA-256, signs the catalog with the production Ed25519 key, publishes
`catalog.json` and `catalog.json.sig`, and verifies the live result. `StoreGate::LIVE` is true. The runbook is
"Releasing a new version" above.

### Simple explanation for stakeholders

> Shaped Kit updates itself through the normal WordPress dashboard. When a developer tags a new version, GitHub builds it, signs it and publishes it to ShapedPlugin's release feed; within about 12 hours every site shows an update notice, and the administrator clicks **Update Now**. Merging code into the GitHub repository alone does not update any website; only a release tag does.

## Rollback and recovery

If a release is defective, release a corrected **higher** version through the normal runbook (for example `1.0.4`
after a bad `1.0.3`). The workflow moves the catalog's stable version to it, and sites update forward.

- Do not edit, overwrite or delete the published ZIP or the catalog by hand. A hand-edited catalog no longer matches
  its signature and every site falls back to the bundled catalog.
- Never publish a lower version: sites only update to a higher one, and the catalog serial only goes up.
- Sites that already installed the defective version stay on it until the fix is released; there is no remote
  rollback.

If a release run fails, the previous signed catalog stays in place, so sites keep the last good release data. See
"When the workflow fails" for each step.

## Proposed implementation files

```text
.github/workflows/release.yml
tools/build-release-catalog.php
tools/verify-release.php
docs/PRODUCTION_READINESS.md
```

The existing CI workflow should remain responsible for validation. The new release workflow should be responsible for approved tag-based publishing only.

## Acceptance criteria

The implementation is complete when:

- Creating `v1.0.1` starts the release workflow.
- The workflow builds the package from the exact tag commit.
- All required tests and package checks pass before publishing.
- The ZIP hash matches the catalog entry.
- The catalog signature verifies with the pinned public key.
- The ZIP, catalog, and signature are published successfully.
- Re-running the workflow cannot overwrite an existing versioned release.
- A clean WordPress site detects the new Kit version.
- The Plugins screen shows the update.
- Update Now installs the verified package.
- A checksum mismatch refuses installation.
- The signing key never appears in logs, repository files, or artifacts.
