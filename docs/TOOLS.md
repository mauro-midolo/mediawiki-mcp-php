# Tool reference

MediaWiki MCP PHP implements **69 tools**: the 22 tools of 1.0.0 (unchanged names and inputs) and 47 new ones. This page is generated from the tool registry with `php .github/scripts/tools-table.php`; `tools/list` is always authoritative.

**Bold** inputs are required. Every tool declares an input schema, an output schema and annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).

## Who sees which tool

A tool is listed for a client only when all of these allow it:

1. it is enabled in the configuration (`tools.enabled` / `tools.disabled`);
2. the client's profile contains its permission (`read`, `edit`, `move`, `upload`, `restore`, `delete`) and its optional per-token tool list includes it;
3. the server switch for that permission is on (`allow_write`, `allow_upload`, `allow_restore`, `allow_delete`).

At call time the MediaWiki account must also hold the matching right (for example `edit`, `createpage`, `move`, `upload`, `delete`). Writes are limited to `namespaces.write` (main namespace by default); reads to `namespaces.read` (all by default).

## Common conventions

- **Pagination**: list tools accept `limit` (1–50 by default, see `limits.max_list_limit`) and return `nextCursor`. Pass it back as `cursor` with the *same* filters until it is `null`. Cursors are signed; changing a filter invalidates them. Some filtered lists can return an empty page with a non-null cursor: keep following it.
- **Chunks**: long texts are split into `limits.chunk_chars` (12,000) characters; use `part` up to `parts`.
- **Revisions**: every single-page edit needs the current `revision` (from `fetch`, `get-page-info` or `get-page-sections`). If the page changed, the call fails with "Revision changed" and nothing is saved. Edits also send `baserevid` (and `basetimestamp` when known) so MediaWiki detects conflicts.
- **Summaries**: `reason` becomes the edit summary, prefixed with `[Wiki MCP]`.
- **Errors**: expected failures are tool results with `isError: true` and a safe message, such as `MediaWiki: protectedpage. The page is protected.`; unsupported features say so explicitly instead of failing silently.
- **Reports**: tools based on Special pages (orphans, dead ends, short pages…) may return data cached by MediaWiki (`cached`, `cachedAt`) or report "MediaWiki report disabled" on wikis with `$wgMiserMode`.

## Confirmation flows

| Operation | Step 1 (no change) | Step 2 (after explicit user approval) |
| --- | --- | --- |
| Delete one page | `prepare-delete` → `ticket` | `delete-page` with the same title, revision, reason, `ticket` and `confirmed: true` |
| Restore an old revision | `compare-revisions` (last part) → `restorePreview` | `restore-revision` with the `restorePreview` fields, `reason` and `confirmed: true` |
| Batch edit | `batch-preview` (or `batch-update` without ticket) → diffs + `ticket` | `batch-update` with the same `edits`, `reason`, `ticket` and `confirmed: true` |
| Batch categories | `batch-add-category` / `batch-remove-category` without ticket | the same call with `ticket` and `confirmed: true` |

Tickets expire after `ticket_ttl` seconds (300), are bound to the client, the exact pages, revisions and planned changes, and **can be used only once**. If any page changes in between, the ticket is rejected and nothing is written. Batch writes report a status per page (`saved`, `unchanged`, `failed`, `error`) and continue after individual failures. There is deliberately no bulk deletion tool.

## Requested capabilities covered by existing tools

To avoid duplicate tools, these names from the 1.x roadmap map to tools that already existed in 1.0.0:

| Requested | Use |
| --- | --- |
| `get-parent-categories` | `get-categories` (works on category pages too) |
| `get-file-info`, `get-file-usage` | `get-file` (metadata, description and paginated usage) |
| `download-file` | `get-file` with `dataPart` (size and types configurable via `limits.max_download_bytes` and `limits.upload_types`) |
| `get-wanted-pages` | `get-broken-links` without `title` (Special:WantedPages) |

## Tools by category

### Pages

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `fetch` | read | 1.0.0 | Read wikitext by exact title. Use part for subsequent chunks up to metadata.parts.<br>Inputs: **id**, part |
| `list-pages` | read | 1.0.0 | List pages by title prefix and namespace (default 0). Filter redirects with all, only or exclude. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: namespace, prefix, redirect, limit, cursor |
| `get-page-info` | read | 1.2.0 | Return metadata of a page: existence, IDs, current revision, size, content model, protection, redirect status and last edit.<br>Inputs: **title** |
| `get-page-sections` | read | 1.2.0 | List the sections of a page (index, level, heading, anchor). Use the index with get-page-section or update-page-section.<br>Inputs: **title** |
| `get-page-section` | read | 1.2.0 | Read the wikitext of one section (0 = lead). Use part for long sections.<br>Inputs: **title**, **section**, part |
| `preview-edit` | read | 1.2.0 | Show the diff that new wikitext would produce, without saving. With section, text replaces only that section.<br>Inputs: **title**, **text**, section, part |
| `get-random-page` | read | 1.2.0 | Return random pages from a namespace (default 0), excluding redirects unless requested.<br>Inputs: namespace, count, includeRedirects |
| `get-related-pages` | read | 1.2.0 | Find pages related to a page: CirrusSearch morelike when available, otherwise pages sharing categories.<br>Inputs: **title**, limit |
| `get-page-links` | read | 1.2.0 | List internal links on a page, optionally in one namespace. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, namespace, limit, cursor |
| `get-external-links` | read | 1.2.0 | List external URLs linked from a page. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, limit, cursor |
| `get-backlinks` | read | 1.0.0 | List pages linking directly to a title, including missing titles. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, limit, cursor |
| `get-redirects` | read | 1.2.0 | List redirects pointing to a page. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, limit, cursor |
| `get-subpages` | read | 1.2.0 | List subpages (Title/...) of a page in the same namespace. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, limit, cursor |
| `create-page` | edit (allow_write) | 1.0.0 | Create a new page in an allowed namespace (main by default) using wikitext.<br>Inputs: **title**, **text**, **reason** |
| `update-page` | edit (allow_write) | 1.0.0 | Replace all wikitext. First read every part with fetch and supply metadata.revision.<br>Inputs: **title**, **revision**, **text**, **reason** |
| `append-page` | edit (allow_write) | 1.0.0 | Append wikitext using metadata.revision from fetch.<br>Inputs: **title**, **revision**, **text**, **reason** |
| `move-page` | move (allow_write) | 1.0.0 | Move a page and leave a redirect. Supply the revision from fetch.<br>Inputs: **title**, **revision**, **destination**, **reason** |
| `update-page-section` | edit (allow_write) | 1.2.0 | Replace the wikitext of one section, including its heading. Use get-page-sections for the index and the current revision.<br>Inputs: **title**, **revision**, **section**, **text**, **reason** |
| `replace-text` | edit (allow_write) | 1.2.0 | Replace literal text in a page. Fails when the text is missing or the count differs from expectedCount. Replaces only the first match unless replaceAll is true.<br>Inputs: **title**, **revision**, **search**, **replace**, replaceAll, caseSensitive, expectedCount, **reason** |

### Search

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `search` | read | 1.0.0 | Search up to ten main namespace pages.<br>Inputs: **query** |
| `advanced-search` | read | 1.2.0 | Search with namespaces, title or text mode, sort order and CirrusSearch filters (intitle, incategory). Unsupported options are reported, not silently ignored. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **query**, namespaces, what, sort, intitle, incategory, limit, cursor |
| `search-by-namespace` | read | 1.2.0 | Full-text search restricted to one namespace. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **query**, **namespace**, limit, cursor |
| `search-in-content` | read | 1.2.0 | Search page text only. exactPhrase searches for the literal phrase. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **query**, namespaces, exactPhrase, limit, cursor |
| `search-by-category` | read | 1.2.0 | Find pages in a category, optionally matching text. Uses CirrusSearch incategory when available, otherwise filters category members by title. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **category**, query, limit, cursor |
| `search-by-author` | read | 1.2.0 | List pages edited (or created, with createdOnly) by a user, optionally filtered by title text. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **user**, query, namespace, createdOnly, limit, cursor |
| `search-by-date` | read | 1.2.0 | List revisions (mode modified) or page creations (mode created) between two ISO 8601 dates, oldest first. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **from**, to, mode, namespace, limit, cursor |

### Categories

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `get-categories` | read | 1.0.0 | List up to 50 categories of one page. Works for category pages too (parent categories).<br>Inputs: **title** |
| `list-categories` | read | 1.0.0 | List categories with page, subcategory and file counts. Omit the namespace from prefix. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: prefix, limit, cursor |
| `get-category-members` | read | 1.0.0 | List direct members of a category. Use its bare name and optional kind. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **category**, kind, limit, cursor |
| `get-category-tree` | read | 1.2.0 | Return the subcategory tree below a category, with member counts. Cycles are detected; large trees are truncated at maxNodes.<br>Inputs: **category**, depth, maxNodes |
| `get-empty-categories` | read | 1.2.0 | List category pages that currently have no members. Follow nextCursor even when items is empty. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-uncategorized-pages` | read | 1.2.0 | List pages without categories (MediaWiki report). kind selects pages, categories, files or templates. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: kind, limit, cursor |
| `add-category` | edit (allow_write) | 1.2.0 | Add a category link to a page. Does nothing when the page already links the category in its wikitext.<br>Inputs: **title**, **revision**, **category**, sortKey, **reason** |
| `remove-category` | edit (allow_write) | 1.2.0 | Remove direct category links from a page. Categories added by templates cannot be removed this way.<br>Inputs: **title**, **revision**, **category**, **reason** |

### History and revisions

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `get-page-history` | read | 1.0.0 | Read the 20 latest revisions of a page.<br>Inputs: **title** |
| `get-recent-changes` | read | 1.0.0 | Read the latest 20 edits and creations in the main namespace. Optional filters: namespace, type, user, limit and cursor.<br>Inputs: namespace, type, user, limit, cursor |
| `get-revision` | read | 1.2.0 | Read the wikitext and metadata of a specific revision ID. Use part for long content.<br>Inputs: **revision**, part |
| `compare-revisions` | read | 1.0.0 | Compare two revisions of the same page. Omit toRevision for the current one. Use the older revision as fromRevision for a restore preview.<br>Inputs: **title**, **fromRevision**, toRevision, part |
| `get-user-contributions` | read | 1.2.0 | List edits by a user, newest first, optionally limited to a namespace and an ISO 8601 date range. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **user**, namespace, from, to, limit, cursor |
| `get-page-contributors` | read | 1.2.0 | List registered users who edited a page and the number of anonymous contributors. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, limit, cursor |
| `restore-revision` | restore (allow_write + allow_restore) | 1.0.0 | Require fresh explicit user approval. Copy restorePreview fields from compare-revisions and add reason and confirmed=true. Preserve history. Never retry automatically.<br>Inputs: **title**, **revision**, **targetRevision**, **ticket**, **reason**, **confirmed** |

### Files

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `get-file` | read | 1.0.0 | Return file metadata, description and usages. Use the bare filename or File: prefix. Optional dataPart returns 24 KiB base64 chunks for local PNG, JPEG, PDF files up to 512 KiB. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **filename**, dataPart, limit, cursor |
| `list-files` | read | 1.2.0 | List uploaded files by name prefix or newest first, optionally filtered by MIME type. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: prefix, mime, sort, limit, cursor |
| `get-file-history` | read | 1.2.0 | List the upload history (versions) of a file. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **filename**, limit, cursor |
| `get-unused-files` | read | 1.2.0 | List files not used on any page (MediaWiki report). Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `upload-file` | upload (allow_upload) | 1.0.0 | Upload a new PNG, JPEG, PDF file up to 512 KiB. Use plain base64 without a data URI. Do not overwrite files.<br>Inputs: **filename**, **base64**, **reason** |

### Analysis and maintenance

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `get-orphan-pages` | read | 1.0.0 | List orphaned pages from the MediaWiki Lonelypages report. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-broken-links` | read | 1.0.0 | Without title show Wantedpages. With title check internal links on that page. Follow nextCursor even when items is empty. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: title, limit, cursor |
| `get-short-pages` | read | 1.2.0 | List the shortest content pages (value = size in bytes). Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-long-pages` | read | 1.2.0 | List the longest content pages (value = size in bytes). Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-double-redirects` | read | 1.2.0 | List redirects that point to other redirects. Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-broken-redirects` | read | 1.2.0 | List redirects that point to missing pages. Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-dead-end-pages` | read | 1.2.0 | List pages without links to other pages. Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-unused-categories` | read | 1.2.0 | List category pages with no members and no use (MediaWiki report). Reports may be cached by MediaWiki. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: limit, cursor |
| `get-wiki-statistics` | read | 1.2.0 | Return site statistics (pages, articles, edits, files, users, active users) and the MediaWiki version. |
| `get-wiki-health` | read | 1.2.0 | Summarise maintenance indicators: statistics plus sampled counts from orphan, wanted, dead-end, redirect, category and file reports. Counts are capped at sampleSize.<br>Inputs: sampleSize |

### Templates

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `list-templates` | read | 1.2.0 | List pages in the Template namespace by prefix. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: prefix, limit, cursor |
| `get-template` | read | 1.2.0 | Read the wikitext of a template and its TemplateData parameter documentation when the TemplateData extension is installed.<br>Inputs: **template**, part |
| `get-page-templates` | read | 1.2.0 | List templates (and other pages) transcluded by a page. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **title**, namespace, limit, cursor |
| `get-template-usage` | read | 1.2.0 | List pages that transclude a template. Pass nextCursor as cursor with the same filters to continue.<br>Inputs: **template**, namespace, limit, cursor |
| `expand-templates` | read | 1.2.0 | Expand templates and parser functions in wikitext and return the resulting wikitext. title sets the page context for magic words.<br>Inputs: **text**, title, part |

### Batch operations

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `batch-fetch` | read | 1.5.0 | Read the wikitext of up to 20 pages in one request. Text is truncated at maxChars per page.<br>Inputs: **titles**, maxChars |
| `batch-preview` | read | 1.5.0 | Preview up to 10 page edits (replace, append, prepend, replace-text, add-category, remove-category) without saving. Returns diffs and, for editors, a ticket for batch-update.<br>Inputs: **edits** |
| `batch-update` | edit (allow_write) | 1.5.0 | Apply the edits previewed by batch-preview. Without ticket it only returns the preview. Show the diffs to the user, wait for explicit approval, then call again with ticket, reason and confirmed=true. Never retry automatically.<br>Inputs: **edits**, **reason**, ticket, confirmed |
| `batch-add-category` | edit (allow_write) | 1.5.0 | Add a category to up to 10 pages. Without ticket it returns a preview; repeat with ticket and confirmed=true after explicit approval.<br>Inputs: **titles**, **category**, sortKey, **reason**, ticket, confirmed |
| `batch-remove-category` | edit (allow_write) | 1.5.0 | Remove a category link from up to 10 pages. Without ticket it returns a preview; repeat with ticket and confirmed=true after explicit approval.<br>Inputs: **titles**, **category**, **reason**, ticket, confirmed |

### Permissions and deletion

| Tool | Permission | Since | Description |
| --- | --- | --- | --- |
| `check-permissions` | read | 1.0.0 | Check effective bot permissions without writing. |
| `prepare-delete` | delete (allow_delete) | 1.0.0 | Show the user the title, revision and reason. Wait for fresh explicit approval before delete-page.<br>Inputs: **title**, **reason** |
| `delete-page` | delete (allow_delete) | 1.0.0 | Delete one page only after explicit confirmation. Copy title, reason, revision and ticket from prepare-delete. Never retry automatically.<br>Inputs: **title**, **revision**, **reason**, **ticket**, **confirmed** |

## Resources and prompts

Besides tools, the server exposes MCP **resources** (`mediawiki://site/info`, `mediawiki://site/statistics`, `mediawiki://site/recent-changes`, `mediawiki://server/tools`), **resource templates** (`mediawiki://page/{title}`, `mediawiki://revision/{revision}`, `mediawiki://category/{category}`, `mediawiki://file/{filename}`) and seven **prompts**: `analyze-wiki-structure`, `find-outdated-content`, `organize-categories`, `find-duplicate-pages`, `improve-internal-links`, `prepare-new-page`, `assess-documentation-quality`. Titles in URIs are percent-encoded with spaces as underscores.

## Limits

API responses are capped at 2 MiB, MCP requests at 1 MiB and tool results at 1 MiB (all configurable). File bytes are only downloaded from `images_path` on the API origin, must match the reported size and SHA-1, and use 24 KiB base64 chunks. Uploads accept PNG, JPEG and PDF up to 512 KiB by default (GIF and WebP can be enabled; SVG never) and never overwrite existing files.
