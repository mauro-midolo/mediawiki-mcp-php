# Tool reference

All names and inputs are available through MCP tools/list. Lists with cursors accept a limit of 1–50. Repeat the same parameters with nextCursor as cursor until it is null, including after an empty filtered page.

| Read tool | Inputs and behavior |
| --- | --- |
| search | query, up to 10 pages from the main namespace |
| fetch | id is an exact title. Use part for successive 12,000-character chunks. Keep metadata.revision for edits. |
| check-permissions | Shows selected effective bot rights and enabled tools. |
| get-categories | title, up to 50 categories |
| get-page-history | title, latest 20 revisions |
| get-recent-changes | Latest 20 creations and edits in the main namespace |
| list-pages | Optional namespace number, prefix and redirect filter (all, only, exclude) |
| list-categories | Optional prefix, returns member counts |
| get-category-members | category without namespace, optional kind (all, page, subcat, file) |
| get-backlinks | title, including missing titles |
| get-orphan-pages | MediaWiki Lonelypages report |
| get-broken-links | Wantedpages or missing internal links from a specific title. Limit counts links examined. |
| get-file | filename, metadata, description and usages. Optional dataPart returns 24 KiB base64 chunks of a same-origin PNG/JPEG/PDF up to 512 KiB. |
| compare-revisions | title, fromRevision and optional toRevision (defaults to current). Use part for long results. |

## Opt-in tools

| Tool | Setting and inputs |
| --- | --- |
| create-page | allow_write. title, text, reason |
| update-page | allow_write. title, revision, full replacement text, reason |
| append-page | allow_write. title, revision, text, reason |
| move-page | allow_write. title, revision, destination, reason. Leaves a redirect. |
| upload-file | allow_upload. filename, base64, reason. New PNG/JPEG/PDF only, up to 512 KiB. |
| prepare-delete | allow_delete. title, reason. Returns a preview and signed ticket. |
| delete-page | allow_delete. Copy title, revision, reason and ticket from preview, then set confirmed to true after approval. |
| restore-revision | allow_write and allow_restore. Compare the old revision to the current one. Copy restorePreview fields from the final part and add reason and confirmed after approval. |

Read every part before replacing a page. Writes target the main namespace except file uploads. Restore uses undo and undoafter to create a revision. It cannot undelete a page. Delete and restore exclude protected pages and the configured homepage. Review [security limitations](../SECURITY.md).

API responses are capped at 2 MiB. MCP requests are capped at 1 MiB. File bytes require a local HTTPS URL under images_path on the API origin. Metadata can still be available for external storage. Reports and category counts can reflect cached MediaWiki data.
