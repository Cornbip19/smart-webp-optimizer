# Smart WebP Optimizer

A WordPress plugin that **compresses and converts** Media Library images to WebP, targets a small file size without sacrificing quality or breaking layout, serves WebP with original-image fallback, and fills in missing alt text.

It does not just convert to WebP; it searches both **quality** and, when enabled, **dimensions** to hit a real size budget while keeping the high-resolution images your theme and page builder depend on.

## How compression works

Each image and each registered sub-size is driven toward a two-tier size budget, highest visual quality first:

1. **Lossless first (PNG graphics)** - for PNG sources such as screenshots, logos, and line art, the plugin tries true lossless WebP. If the lossless file fits your budget it is used as-is, with zero quality loss. Requires Imagick with WebP, or PHP 8.1+ GD.
2. **Target (default 75 KB)** - otherwise the image is compressed with high-quality lossy WebP to land under this size while keeping quality at or above the floor.
3. **Maximum (default 200 KB)** - used only when the target cannot be met without dropping below the minimum quality.
4. **Best effort** - when even the maximum cannot be reached, the smallest valid WebP is kept and clearly flagged in the results.

### Already-used images are served as WebP automatically

Converting a Media Library image writes a WebP file such as `image-swo.webp` while preserving the original file. With **Serve WebP on the front end** enabled, rendered page output gets fallback-preserving delivery markup:

- `<img>` tags keep original `src` and `srcset` fallback URLs.
- WebP candidates are added through `<picture><source type="image/webp">`.
- Inline background images keep their original `url(...)` declaration and add an `image-set()` declaration when the plugin has a known WebP pair.

This works at output time, so page-builder data and serialized content are not corrupted. Rollback removes the delivery map for an image and restores its original metadata.

### Your layout is safe by default

**Resizing is off by default.** The plugin changes format and quality, never your image dimensions, so featured images, hero/full-width sections, galleries, and page-builder layouts keep their full resolution. If you opt in to resizing under Settings > Allow resizing large images, it never shrinks an image below your configured minimum dimension.

Originals are always preserved, so every change is reversible from the **Rollback** action.

### Page builders and serialized content

The **Also rewrite image URLs permanently in post/page content** option is now an advanced/legacy option and is off for new installs. It rewrites image URLs in standard post content for the Classic and Block editors. Posts that contain PHP-serialized data are intentionally skipped during URL replacement to avoid corruption, and the optimizer logs when this happens.

## Requirements and compatibility

- WordPress 6.0+, PHP 7.4+
- An image editor with WebP support (Imagick or GD). The admin screen warns you up front if WebP is not available.
- All CSS, JS, options, meta keys, REST routes, and hooks are namespaced (`swo` / `SWO_`) and admin assets load only on the optimizer screen.

## Admin

Find it under **Media > Image Optimizer**:

- **Dashboard** - live stats, a one-click **Scan > Optimize** flow, a streaming results feed, pause/resume, and rollback.
- **Settings** - size budget, minimum quality, resizing limits, automation, uninstall cleanup controls, and deletion-readiness diagnostics.
- **Activity Log** - a record of recent runs.

## Uninstall and deletion safety

The plugin never writes runtime data inside its own plugin directory. Temporary probe files live under `wp-content/uploads/smart-webp-optimizer-temp`, generated WebP files live beside the original uploads, and plugin-created files are chmod-normalized with WordPress file/dir modes where possible.

Uninstall defaults are conservative:

- Keep optimized WebP files after uninstall: on.
- Delete plugin cache and updater transients: on.
- Delete logs and temporary probe files: on.
- Delete plugin settings and optimization history: off.

If you turn off **Keep optimized WebP files after uninstall**, uninstall first restores original attachment metadata, MIME types, and tracked content replacements, then deletes only tracked `-swo*.webp` files inside uploads. Original uploaded media is never deleted.

The **Deletion readiness** panel checks plugin-directory writability, unexpected runtime/development files, upload temp status, tracked WebP cleanup data, and WordPress filesystem method. Failed cleanup paths are logged to the PHP error log and stored in `swo_uninstall_report` for admin review.

## Updates (handled through GitHub)

This plugin updates itself from this repository's **GitHub Releases**. Once installed, new versions appear under **Plugins > Installed Plugins** like any other update.

### Shipping a new version

1. Bump the `Version:` header and the `VERSION` constant in `smart-webp-optimizer.php`.
2. Commit and push to `main`.
3. Tag the release and push the tag:
   ```bash
   git tag v1.3.2
   git push origin v1.3.2
   ```
4. The included GitHub Action (`.github/workflows/release.yml`) builds a clean plugin zip and attaches it to the GitHub Release. The updater prefers that zip asset, so production installs do not receive development files.

The version in the header and the release tag must match. A leading `v` is optional, such as `v1.3.2` or `1.3.2`.

### Private repositories

If you make this repo private, define a token in `wp-config.php` so sites can authenticate to the API and download:

```php
define( 'SWO_GITHUB_TOKEN', 'ghp_your_token_with_repo_scope' );
```

Private release assets are downloaded through the GitHub API asset endpoint with the token. The token is scoped to GitHub API/codeload hosts only and is never sent to the storage redirect target.

## Changelog

### 1.3.2
- Admin UI: exact optimizer-page asset enqueueing, filemtime cache-busting, visible REST/load errors, and ASCII-safe UI strings.
- Front-end delivery: fallback-preserving `<picture>` WebP sources for images, fallback-preserving `image-set()` support for inline backgrounds, reverse WebP-to-original mapping for legacy content, and original URLs retained as fallback.
- Settings: new schema marker and safer new-install default for permanent content replacement while preserving explicit legacy settings.
- Optimization reliability: probe files prefer an uploads temp directory, URL maps only record verified WebP files, and updater payloads include both `version` and `new_version` where appropriate.
- Uninstall hardening: safe cleanup settings, upload-temp cleanup, generated-file permission normalization, deletion-readiness diagnostics, and path-level cleanup failure reports.

### 1.3.1
- Updater reliability: added a **Check for updates** link on the Plugins screen that clears the plugin release cache and WordPress update transient and forces an immediate re-check.
- Added the WordPress 5.8+ `update_plugins_github.com` detection path alongside the existing transient injection.
- A confirmation notice reports whether an update was found. No changes to image handling or site data.

### 1.3.0
- Serve WebP on the front end automatically for images already used in pages, widgets, and page builders.
- A one-time migration builds the delivery map from images converted before this version.
- Scheme-aware matching covers http/https site moves. Map entries are removed on rollback and attachment deletion.

### 1.2.0
- Fixed live-site layout breakage by making resizing off by default.
- Removed the destructive shrink-below-minimum fallback. When resizing is enabled, images are never reduced below the configured minimum dimension.
- Added lossless WebP for PNG graphics when it fits the size budget, with automatic lossy fallback.
- URL replacement skips posts containing serialized data to prevent corruption.
- Admin warnings and results now surface WebP support, final dimensions, lossless state, and partial rollback failures.
- Updater fixes authenticated downloads for private-repo release assets and ships a clean plugin zip through `.distignore`.
- Robustness improvements include multisite activation, new-site seeding, uninstall cleanup, text-domain loading, grouped status counts, primed meta cache during scans, and temp-dir fallback.

### 1.1.1
- Load the GitHub updater defensively so a missing file never blocks activation.

### 1.1.0
- Real two-tier compression, redesigned admin UI, and GitHub-based updates.

## License

GPL-2.0-or-later.
