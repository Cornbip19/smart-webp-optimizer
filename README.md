# Smart WebP Optimizer

A WordPress plugin that **compresses and converts** Media Library images to WebP, targeting a small file size without sacrificing quality — then keeps your pages pointed at the optimized files and fills in missing alt text.

It does not just convert to WebP; it searches both **dimensions and quality** to hit a real size budget.

## How compression works

Each image (and each registered sub-size) is driven toward a two-tier size budget:

1. **Target (default 75 KB)** — the image is compressed, and resized if needed, to land under this size while keeping WebP quality at or above the floor.
2. **Maximum (default 200 KB)** — used only when the target can't be met without dropping below the minimum quality. The image keeps the largest dimensions that fit under this ceiling.

Originals are always preserved, so every change is reversible from the **Rollback** action.

## Admin

Find it under **Media → Image Optimizer**:

- **Dashboard** — live stats, a one-click **Scan → Optimize** flow, a streaming results feed (original → new size, savings, outcome), pause/resume, and rollback.
- **Settings** — size budget, minimum quality, resizing limits, and automation (auto-optimize uploads, re-optimize from originals, alt text, URL replacement).
- **Activity Log** — a record of recent runs.

## Updates (handled through GitHub)

This plugin updates itself from this repository's **GitHub Releases** — no wordpress.org listing required. Once installed, new versions appear under **Plugins → Installed Plugins** like any other update.

### Shipping a new version

1. Bump the `Version:` header in `smart-webp-optimizer.php`.
2. Commit and push to `main`.
3. Tag the release and push the tag:
   ```bash
   git tag v1.1.1
   git push origin v1.1.1
   ```
4. The included GitHub Action (`.github/workflows/release.yml`) creates a Release for that tag automatically. Within the update cache window (~6 hours, or immediately via **Dashboard → Updates → Check again**), connected sites are offered the update.

The version in the header and the release tag must match (a leading `v` is optional, e.g. `v1.1.1` or `1.1.1`).

### Private repositories

If you make this repo private, define a token in `wp-config.php` so sites can authenticate to the API and download:

```php
define( 'SWO_GITHUB_TOKEN', 'ghp_your_token_with_repo_scope' );
```

## Requirements

- WordPress 6.0+
- PHP 7.4+
- An image editor with WebP support (Imagick or GD)

## License

GPL-2.0-or-later.
