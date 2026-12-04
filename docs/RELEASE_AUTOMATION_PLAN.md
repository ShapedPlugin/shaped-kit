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

The existing CI workflow builds and verifies the package through `npm run package`, and runs the PHP, integration,
JavaScript, and lint suites. The release workflow in `.github/workflows/release.yml` now performs the publishing
steps from an approved version tag. Production deployment is still blocked until the hosting credentials, remote
path, and signing key are configured in GitHub Actions.

The consumer-side updater is already implemented in `src/Store/SelfUpdater.php`. The production infrastructure requirements are documented in `docs/PRODUCTION_READINESS.md`.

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

### Not yet implemented in production

The publishing side is still required:

- Build a release ZIP for every approved version tag.
- Upload the ZIP to the production package host.
- Generate the matching catalog version and SHA-256 value.
- Sign the catalog with the production Ed25519 key.
- Publish `catalog.json` and `catalog.json.sig`.
- Enable `StoreGate::LIVE` after the production endpoints are verified.

Until those publishing steps are live, the installed Kit has the ability to receive and safely install an update, but there is no production release feed that can announce new code to customer sites.

### Simple explanation for stakeholders

> Shaped Kit already knows how to receive updates safely through the normal WordPress dashboard. When a new version is published, WordPress will show an update notice and the administrator can click **Update Now**. The remaining work is to automate the release pipeline that builds the new ZIP, publishes it, updates and signs the catalog, and makes the release visible to installed sites. Merging code into the public GitHub repository alone does not update customer websites.

## Rollback and recovery

If a release is defective:

- Do not overwrite the published ZIP.
- Remove the defective version from the catalog's current stable pointer.
- Publish a corrected higher version, such as `v1.0.2`.
- Recalculate and sign the catalog.
- Keep the defective package available for audit if required.
- Never publish a lower version as a normal update.

If catalog publication fails, the previous signed catalog must remain available so existing sites continue using the last known-good release data.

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
