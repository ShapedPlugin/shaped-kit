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

The existing CI workflow already builds and verifies the package through `npm run package`, and runs the PHP, integration, JavaScript, and lint suites.

The following release-publishing pieces are not yet automated:

- Creating a GitHub release from a version tag.
- Publishing the release ZIP to the ShapedPlugin download host.
- Generating or updating the remote `catalog.json`.
- Signing `catalog.json`.
- Publishing `catalog.json` and `catalog.json.sig` atomically.
- Verifying the public production endpoints after deployment.

The consumer-side updater is already implemented in `src/Store/SelfUpdater.php`. The production infrastructure requirements are documented in `docs/PRODUCTION_READINESS.md`.

## Phase 1: Production infrastructure setup

### 1. Select the deployment transport

Choose one secure deployment method for the release workflow:

- Restricted SFTP/SSH deployment account.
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
