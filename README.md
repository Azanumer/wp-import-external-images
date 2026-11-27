# WP Import External Images

Finds hotlinked images in your posts — images hosted on other websites — downloads them into your Media Library, and rewrites the URLs to local ones, so a dead image host can never break your content.

## Why

Migrated a site, imported content from elsewhere, or pasted images from another site? Those `<img>` tags still point at someone else's server. When that host goes down, changes hotlink protection, or deletes the file, your posts show broken images — and you're leaking your visitors' referrers to a third party. Local hosting fixes all of it.

## How it works

1. Go to **Tools → Import External Images**. The scan lists every post/page containing an externally hosted image, with the URLs.
2. Click **Import all external images**. Posts are processed in batches of 10 per request with an automatic redirect to the next batch, so large sites don't time out.
3. Each image is downloaded (20s timeout, max 10 MB, must be an `image/*` Content-Type), sideloaded into the Media Library via `media_handle_sideload()`, and every occurrence of its URL in the post content is replaced with the local attachment URL — including the same URL inside `srcset` attributes.

## Safety

- **Never downloads twice** — a source-URL → attachment-ID map is stored, so the same hotlinked image used in 50 posts is downloaded once and re-used.
- **Your images are never touched** — relative URLs, `data:` URLs and images already on your own domain are skipped automatically.
- **Dry run first** — the "Dry run" button lists everything it would import without downloading a single file.
- **Failures don't stop the run** — a dead URL is recorded in the final report and the batch carries on.
- **Nothing is deleted** — the original external file stays where it is; only your post content changes. Uninstalling the plugin keeps the imported attachments (they're normal Media Library items now).

## Filters

- `wiei_post_types` — post types to scan (default `post`, `page`).
- `wiei_max_file_size` — max download size in bytes (default 10 MB).
- `wiei_skip_hosts` — extra hosts to ignore, e.g. your CDN: `add_filter( 'wiei_skip_hosts', fn() => array( 'cdn.example.com' ) );`
- `wiei_batch_size` — posts per import request (default 10).

## Requirements

- WordPress 5.8+
- PHP 7.4+

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
