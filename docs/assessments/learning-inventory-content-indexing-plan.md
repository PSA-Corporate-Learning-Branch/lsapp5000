# Learning Inventory: Content Indexing and Search Plan

**Date**: March 2026
**Author**: Corporate Learning Branch
**Status**: Proposal

## Executive Summary

The learning inventory currently catalogs file metadata (paths, sizes, timestamps) for the 48GB `/Learning` folder on KEPLER. This plan proposes expanding it to read and index the *contents* of text-based files, making the entire folder full-text searchable and laying the groundwork for link analysis, broken link detection, and content change monitoring.

The work is organized into four phases that can be delivered incrementally. The core indexing (Phase 1) and search UI (Phase 2) provide immediate value for the OpenShift migration — being able to search across 260,000 files to find every reference to a specific URL, domain, or string. Phases 3 and 4 add link analysis and binary file support.

**Key metrics**:

| Metric | Value |
|--------|-------|
| Total files | 260,338 |
| Total folder size | 48.4 GB |
| Estimated indexable text files | 50,000–100,000 |
| Estimated text content size | 3–5 GB |
| Expected database growth | 4–7 GB |
| Initial full index time | 30–60 minutes (can be spread over multiple nights) |

---

## What Gets Indexed

### Tier 1 — Direct text content (Phases 1–3)

Files that can be read directly with `file_get_contents()`. These are the highest-value targets.

| Extension | Why |
|-----------|-----|
| `.html`, `.htm` | Course content lives in HTML — this is the primary use case |
| `.js` | Contains URLs, API endpoints, configuration strings, embedded content paths |
| `.css` | Contains URL references (`url(...)`, `@import`) |
| `.json` | SCORM manifests, configuration data, content metadata |
| `.xml` | SCORM manifests (`imsmanifest.xml`), configuration, content descriptors |
| `.txt`, `.csv` | Documentation, data files, readmes |
| `.php`, `.asp`, `.aspx` | Server-side code (if present in this folder) |

### Tier 2 — Extracted text from binary formats (Phase 4)

Binary files that require parsing to extract text. Deferred because they add complexity, though Office Open XML (DOCX/PPTX) is surprisingly feasible in pure PHP.

| Format | Extraction method | Notes |
|--------|------------------|-------|
| `.docx`, `.pptx` | PHP `ZipArchive` + XML parsing | Office Open XML is just a ZIP of XML files — PHP can handle this natively with no external dependency |
| `.pdf` | `smalot/pdfparser` library or `pdftotext` CLI | Valuable but adds a dependency to install on the server |

### Excluded from indexing

| Extensions | Reason |
|-----------|--------|
| `.mp4`, `.mp3`, `.flv`, `.swf`, `.wmv`, `.avi` | Binary media — no extractable text |
| `.png`, `.jpg`, `.gif`, `.svg`, `.bmp`, `.ico` | Images |
| `.woff`, `.ttf`, `.eot` | Fonts |
| `.zip`, `.gz`, `.jar` | Archives — would need decompression |
| `.psd`, `.cptx` | Design/authoring source files |
| `.dll` | Binaries |

### Size guard

Files over **10MB** are skipped even if they match a text extension. A 10MB HTML file is almost certainly auto-generated or contains embedded Base64 data. This protects both memory usage and database size. The threshold is configurable via CLI flag (`--max-size`).

---

## Storage Strategy

### How much space does this need?

The folder is 48GB, but most of that is media:

| Category | Size | Indexable? |
|----------|------|-----------|
| Video (.mp4, .flv, .wmv, .avi) | ~22.5 GB | No |
| Flash (.swf) | 5.5 GB | No |
| Audio (.mp3) | 1.9 GB | No |
| Images (.png, .jpg) | 3.1 GB | No |
| Captivate source (.cptx) | 3.6 GB | No |
| Archives (.zip, .gz, .jar) | 3.2 GB | No |
| **Text-based files** | **~5–8 GB** | **Yes** |

Estimated database growth:

| Component | Estimated Size |
|-----------|---------------|
| `file_contents` table (raw text) | 3–5 GB |
| FTS5 index (compressed postings lists) | 1–2 GB |
| `file_links` table (500K–2M link records) | 50–100 MB |
| `content_change_log` + `index_runs` | 10–20 MB |
| **Total** | **4–7 GB** |

This is substantial but manageable. SQLite handles multi-GB databases well, especially with WAL mode (already enabled). The server has 16GB RAM.

### Same database or separate?

**Same database** (`learning_inventory.db`). The content tables have foreign keys to `files.id`, and the core use case — searching content and displaying file metadata together — requires JOINs. A separate database would make these JOINs impossible.

### FTS5 external content mode

The FTS5 virtual table uses **external content** mode (the same pattern used by `courses_fts` in the main app's `search.php`). This means FTS5 stores only the search index and references the `file_contents` table for the actual text, roughly halving the FTS storage overhead.

---

## Database Schema

All new tables go in `learning_inventory.db`.

### `file_contents` — stores the actual file content

```sql
CREATE TABLE file_contents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    file_id INTEGER NOT NULL UNIQUE,
    content TEXT NOT NULL,
    content_hash TEXT NOT NULL,        -- SHA-256 for change detection
    content_size INTEGER NOT NULL,     -- Length in bytes of extracted text
    encoding TEXT,                     -- Detected encoding (UTF-8, ISO-8859-1, etc.)
    indexed_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE
);
CREATE INDEX idx_fc_file_id ON file_contents(file_id);
CREATE INDEX idx_fc_content_hash ON file_contents(content_hash);
```

### `file_contents_fts` — FTS5 full-text search index

```sql
CREATE VIRTUAL TABLE file_contents_fts USING fts5(
    file_id UNINDEXED,
    name,              -- filename (for boosted name matches)
    content,           -- the full text
    content='file_contents',
    content_rowid='id',
    tokenize='porter unicode61'
);
```

The `porter unicode61` tokenizer enables English stemming ("learning" matches "learned", "learns") while handling Unicode correctly.

Triggers keep the FTS index in sync with the content table:

```sql
CREATE TRIGGER fts_insert AFTER INSERT ON file_contents BEGIN
    INSERT INTO file_contents_fts(rowid, file_id, name, content)
    SELECT new.id, new.file_id, f.name, new.content
    FROM files f WHERE f.id = new.file_id;
END;

CREATE TRIGGER fts_delete BEFORE DELETE ON file_contents BEGIN
    DELETE FROM file_contents_fts WHERE rowid = old.id;
END;

CREATE TRIGGER fts_update AFTER UPDATE OF content ON file_contents BEGIN
    DELETE FROM file_contents_fts WHERE rowid = old.id;
    INSERT INTO file_contents_fts(rowid, file_id, name, content)
    SELECT new.id, new.file_id, f.name, new.content
    FROM files f WHERE f.id = new.file_id;
END;
```

### `file_links` — extracted URLs and cross-references

```sql
CREATE TABLE file_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_file_id INTEGER NOT NULL,     -- The file that contains the link
    target_url TEXT NOT NULL,            -- The URL/path as written in the source
    target_file_id INTEGER,             -- FK to files.id if resolved (NULL for external)
    link_type TEXT NOT NULL,            -- 'href', 'src', 'url', 'import', 'action', 'data'
    context TEXT,                       -- Tag context: 'a.href', 'img.src', 'script.src'
    is_external INTEGER NOT NULL DEFAULT 0,
    is_broken INTEGER,                  -- 1 if internal URL doesn't resolve to a known file
    line_number INTEGER,                -- Line in source file where link appears
    extracted_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (source_file_id) REFERENCES files(id) ON DELETE CASCADE,
    FOREIGN KEY (target_file_id) REFERENCES files(id) ON DELETE SET NULL
);
CREATE INDEX idx_fl_source ON file_links(source_file_id);
CREATE INDEX idx_fl_target ON file_links(target_file_id);
CREATE INDEX idx_fl_target_url ON file_links(target_url);
CREATE INDEX idx_fl_is_broken ON file_links(is_broken) WHERE is_broken = 1;
CREATE INDEX idx_fl_is_external ON file_links(is_external) WHERE is_external = 1;
```

### `content_change_log` — tracks content changes between index runs

```sql
CREATE TABLE content_change_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    file_id INTEGER NOT NULL,
    previous_hash TEXT NOT NULL,
    new_hash TEXT NOT NULL,
    previous_size INTEGER NOT NULL,
    new_size INTEGER NOT NULL,
    detected_at TEXT NOT NULL DEFAULT (datetime('now')),
    index_run_id INTEGER,
    FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE
);
CREATE INDEX idx_ccl_file_id ON content_change_log(file_id);
CREATE INDEX idx_ccl_detected ON content_change_log(detected_at);
```

### `index_runs` — indexer execution history

```sql
CREATE TABLE index_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at TEXT NOT NULL,
    completed_at TEXT,
    run_type TEXT NOT NULL DEFAULT 'incremental',
    files_indexed INTEGER DEFAULT 0,
    files_updated INTEGER DEFAULT 0,
    files_skipped INTEGER DEFAULT 0,
    content_changes_detected INTEGER DEFAULT 0,
    links_extracted INTEGER DEFAULT 0,
    total_content_size INTEGER DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running',
    error_message TEXT
);
```

### Additions to existing `files` table

```sql
ALTER TABLE files ADD COLUMN is_indexable INTEGER NOT NULL DEFAULT 0;
ALTER TABLE files ADD COLUMN content_indexed_at TEXT;
ALTER TABLE files ADD COLUMN content_hash TEXT;
```

`is_indexable` is set by the scanner based on extension and size, so the indexer doesn't have to re-evaluate on every run.

---

## Content Indexer CLI Tool

A new CLI tool: `tools/learning-content-index.php`

Runs **after** the nightly filesystem scanner. Follows the same patterns as `learning-folder-scan.php` and `newsletter-subscriber-audit.php`.

### Usage

```bash
php tools/learning-content-index.php                           # Incremental index
php tools/learning-content-index.php --full                    # Re-index everything
php tools/learning-content-index.php --batch=500               # Files per commit batch
php tools/learning-content-index.php --delay=50                # Milliseconds between batches
php tools/learning-content-index.php --max-size=10485760       # Skip files over N bytes
php tools/learning-content-index.php --extensions=html,js,css  # Override extension list
php tools/learning-content-index.php --links-only              # Only extract links, skip FTS
php tools/learning-content-index.php --dry-run                 # Preview without changes
```

### Processing pipeline (per file)

1. **Read** — `file_get_contents($fullPath)` with encoding detection
2. **Normalize encoding** — Detect charset (UTF-8, ISO-8859-1, Windows-1252 are the likely candidates for old Windows-authored HTML). Convert to UTF-8 with `mb_convert_encoding()`
3. **Hash** — `hash('sha256', $content)`. Compare against stored hash. If unchanged, skip
4. **Store** — INSERT or UPDATE `file_contents` with the raw text
5. **Extract links** (HTML/CSS/JS only) — Parse content for URLs, store in `file_links`
6. **Log changes** — If hash differs, write to `content_change_log`

### Incremental mode (default)

Only processes files that are either:
- Not yet indexed (`content_indexed_at IS NULL`)
- Modified since last index (`modified_at > content_indexed_at`)

```sql
SELECT f.id, f.full_path, f.extension, f.size_bytes, f.modified_at,
       fc.content_hash AS stored_hash, fc.indexed_at
FROM files f
LEFT JOIN file_contents fc ON fc.file_id = f.id
WHERE f.is_indexable = 1
  AND f.queue_status IS NULL
  AND (fc.id IS NULL OR f.modified_at > fc.indexed_at)
ORDER BY CASE WHEN fc.id IS NULL THEN 0 ELSE 1 END,
         f.modified_at DESC
LIMIT :batch
```

### Link extraction strategy

**HTML files** — use PHP's built-in `DOMDocument` (no external dependency):

```php
$dom = new DOMDocument();
@$dom->loadHTML($content, LIBXML_NOERROR);
// Extract: a[href], img[src], script[src], link[href], form[action],
//          source[src], video[src], audio[src], iframe[src], object[data]
```

**CSS files** — regex for URL references:

```php
preg_match_all('/url\s*\(\s*[\'"]?([^\'")]+)/i', $content, $matches);
preg_match_all('/@import\s+[\'"]([^"\']+)/i', $content, $matches);
```

**JS files** — regex for common URL patterns:

```php
// File path references
preg_match_all('/[\'"]([^"\']*(?:\.html|\.htm|\.css|\.js|\.php)[^"\']*)[\'"]/', $content, $matches);
// HTTP URLs
preg_match_all('/[\'"]?(https?:\/\/[^\s\'">]+)/i', $content, $matches);
```

### Link resolution

After extracting a raw URL from a source file:

1. **Absolute external** (`https://...`) — Mark `is_external = 1`, `target_file_id = NULL`
2. **Absolute internal** (starts with `/learning/` or the base URL) — Convert to filesystem path, look up in `files` table
3. **Relative** (`../images/logo.png`) — Resolve relative to the source file's directory, look up in `files` table
4. **Fragment-only** (`#section`) or **JavaScript** (`javascript:void(0)`) — Skip
5. **Unresolvable internal** — Looks like a file path but doesn't match any known file: mark `is_broken = 1`

### Broken link detection

After each indexer run, re-check internal links:

```sql
-- Links whose target file has been deleted
UPDATE file_links SET is_broken = 1
WHERE is_external = 0
  AND target_file_id IS NOT NULL
  AND target_file_id NOT IN (SELECT id FROM files);

-- Internal links that never resolved to a file
UPDATE file_links SET is_broken = 1
WHERE is_external = 0
  AND target_file_id IS NULL
  AND target_url NOT LIKE 'http%'
  AND target_url NOT LIKE 'mailto:%'
  AND target_url NOT LIKE 'javascript:%'
  AND target_url NOT LIKE '#%';
```

---

## Search Capabilities

### Full-text search (FTS5)

Using FTS5's `MATCH` syntax with `bm25()` ranking, the same pattern used by the main app's `search.php`:

```sql
SELECT f.full_path, f.name, f.extension, f.root_folder, f.size_bytes,
       snippet(file_contents_fts, 2, '<mark>', '</mark>', '...', 40) AS snippet,
       bm25(file_contents_fts) AS rank
FROM file_contents_fts fts
JOIN file_contents fc ON fc.id = fts.rowid
JOIN files f ON f.id = fc.file_id
WHERE file_contents_fts MATCH :query
ORDER BY rank
LIMIT 50
```

FTS5 supports rich query syntax out of the box:

| Query type | Example | What it matches |
|-----------|---------|-----------------|
| Simple terms | `corporate learning` | Files containing both words |
| Phrase | `"corporate learning framework"` | Exact phrase |
| Boolean | `learning AND framework NOT outdated` | Boolean logic |
| Column-scoped | `name:README` | Match only in filename |
| Prefix | `learn*` | learning, learned, learner |
| Proximity | `NEAR(corporate learning, 5)` | Terms within 5 words of each other |

### URL/link search

For finding every file that references a specific URL or domain, the FTS tokenizer would break URLs into fragments — not useful. Instead, query the `file_links` table directly:

```sql
-- Find all files that link to a specific URL pattern
SELECT f.full_path, fl.link_type, fl.context, fl.line_number
FROM file_links fl
JOIN files f ON f.id = fl.source_file_id
WHERE fl.target_url LIKE '%example.com%'
ORDER BY f.root_folder, f.name;
```

### Exact string search (fallback)

For cases where FTS tokenization isn't appropriate (e.g., searching for a specific code snippet, email address, or partial URL), a direct `LIKE` query on `file_contents`:

```sql
SELECT f.full_path, f.name
FROM file_contents fc
JOIN files f ON f.id = fc.file_id
WHERE fc.content LIKE '%specific.string.here%'
```

This is slower than FTS (scans all rows) but acceptable for occasional administrative queries.

### Regex search (CLI only)

SQLite does not support regex natively. Rather than adding an extension, provide regex search as a CLI tool:

```bash
php tools/learning-content-search.php --regex='https?://oldserver\.example\.com/[^ "]*'
```

This avoids adding complexity to the web UI while still providing the capability for administrative use.

---

## Change Tracking

### How it works

Each time the indexer processes a file, it computes `SHA-256(content)` and compares against the stored `content_hash`. If different:

1. Insert a row into `content_change_log` with previous and new hash/size
2. Update the content in `file_contents` (triggers FTS re-index automatically)
3. Re-extract links (delete old `file_links` for this file, insert new ones)
4. Increment the run's `content_changes_detected` counter

### What this enables

- **Dashboard card**: "12 files changed content since last week"
- **Change history per file**: Timeline of content modifications with size deltas
- **Monitoring**: Surface unexpected changes to high-value files
- **Link rot detection**: When a file is deleted (scanner orphan cleanup), all `file_links` pointing at it become broken — a periodic query detects this

### Why not store diffs?

Full diff storage (storing the previous version alongside the new one) is expensive and complex. The plan stores only the hash and size delta. If a user wants to see *what* changed, the current content is available in the database and the previous hash confirms that a change occurred. Storing N previous versions could be a future enhancement but is out of scope for the initial implementation.

---

## Link Analysis

With the `file_links` table populated, the system can answer questions like:

| Question | Query approach |
|----------|---------------|
| Which files link to this file? | `WHERE target_file_id = ?` |
| What external domains are referenced across the folder? | Aggregate `target_url` WHERE `is_external = 1`, extract domain |
| Which internal links are broken? | `WHERE is_broken = 1` |
| Find all references to a specific domain | `WHERE target_url LIKE '%domain.com%'` |
| Which files reference Flash content? | Links targeting `.swf` or `.flv` files |
| What is the internal link graph for a course? | All links within a `root_folder` |
| How many files have no outbound links? | LEFT JOIN `file_links` IS NULL |
| Which files are the most linked-to? | `GROUP BY target_file_id ORDER BY COUNT(*) DESC` |

---

## UI Pages

### Content Search (`learning-inventory/search.php`)

Standard sidebar + main content layout (matching existing inventory pages).

**Sidebar**: Navigation links, search scope filters (extension, root folder, date range), search mode toggle (full-text vs exact match).

**Main content**:
- Large search input field
- Results list: file name, path, snippet with highlighted matches, size, modified date
- Each result links to the file URL and a content detail view
- Pagination (50 per page)
- Result count and search time

### Link Analysis (`learning-inventory/links.php`)

**Sidebar**: Navigation, link summary stats (total, external, broken, unique domains), quick filters.

**Main content**:
- Summary cards: total links, broken links count, external domains count
- Top external domains table (domain, reference count)
- Broken links table (source file, target URL, link type)
- URL search input for finding all references to a pattern

### File Content Detail

Either a new page or an enhancement to the file browser. For any indexed file, show:
- Content preview (first 500 lines in a `<pre>` block)
- Outbound links table (all links from this file)
- Inbound links table (all files that link to this file)
- Change history timeline (dates and size deltas)

### Dashboard additions

New cards on the existing `learning-inventory/index.php`:
- **Indexed Files**: count and percentage of total
- **Content Changes**: changes detected in the last 7 days
- **Broken Links**: count with link to the analysis page
- **Last Index Run**: status and stats

---

## Integration with Existing Scanner

### Scanner modification (minimal)

The filesystem scanner (`tools/learning-folder-scan.php`) gets one addition: set `is_indexable` on each file during the scan based on extension and size. This is a lightweight check:

```php
$indexableExtensions = ['.html', '.htm', '.js', '.css', '.json', '.xml',
                        '.txt', '.csv', '.php', '.asp', '.aspx'];
$maxIndexableSize = 10 * 1024 * 1024;
$isIndexable = in_array($extension, $indexableExtensions) && $sizeBytes <= $maxIndexableSize ? 1 : 0;
```

The scanner remains lightweight — it only reads filesystem metadata (stat calls). It does **not** read file contents.

### Scheduling

The content indexer runs separately, after the scanner completes:

```
# Windows Task Scheduler
1:00 AM  -- Filesystem scan
php tools/learning-folder-scan.php >> storage\sync\logs\learning-scan.log 2>&1

1:30 AM  -- Content indexer (30 min after scan)
php tools/learning-content-index.php >> storage\sync\logs\learning-index.log 2>&1
```

Keeping them separate means:
- The scanner stays fast (~2 minutes for 260K files)
- The indexer can be throttled independently
- They can have different schedules (e.g., index weekly instead of nightly)
- No I/O contention between the two

---

## Performance Considerations

### Initial full index timing

| Step | Estimated time |
|------|---------------|
| Reading 50K–100K text files from disk | 8–17 minutes |
| SHA-256 hashing | Negligible (included in read time) |
| FTS5 INSERT (100K rows) | ~20 seconds |
| Link extraction via DOMDocument (30K HTML files) | 25–50 minutes |
| **Total** | **30–60 minutes** |

### Spreading the initial index

For a production server, the initial index can be spread over multiple nights using `--batch`:

```bash
# Process 5,000 files per nightly run
php tools/learning-content-index.php --batch=5000 --delay=100
```

At 50K–100K indexable files, the full index completes in 10–20 nights. After that, incremental runs process only changed files — typically very few per night.

### Memory

Files are read one at a time. The 10MB size guard ensures no single file exhausts memory. PHP's default 128MB limit is more than sufficient.

### Server impact

The server is a production IIS box with 16GB RAM. Mitigation strategies:
- Configurable batch size and delay between batches
- Run during off-hours only (nightly)
- `--batch` flag for limiting work per run
- WAL mode handles concurrent reads from the dashboard during indexing

---

## Phased Implementation

### Phase 1: Schema and Content Indexing (Core)

**New files**:
- `tools/migrate_learning_inventory_content_index.php` — migration
- `tools/learning-content-index.php` — CLI indexer

**Modified files**:
- `tools/learning-folder-scan.php` — add `is_indexable` classification

**Deliverables**: Content is indexed, FTS5 is populated, change detection works. Verifiable via `sqlite3` CLI queries.

**Estimated effort**: 2–3 days

### Phase 2: Full-Text Search UI

**New files**:
- `learning-inventory/search.php` — search page

**Modified files**:
- `learning-inventory/includes/sidebar_nav.php` — add search nav item
- `learning-inventory/index.php` — add indexing stats cards

**Deliverables**: Users can search file contents from the browser.

**Estimated effort**: 1–2 days

### Phase 3: Link Analysis

**New files**:
- `learning-inventory/links.php` — link analysis page

**Modified files**:
- `learning-inventory/includes/sidebar_nav.php` — add link analysis nav item
- `learning-inventory/index.php` — add broken links card

**Deliverables**: Extracted links visible, broken links surfaced, external domain inventory.

**Estimated effort**: 2–3 days

### Phase 4: Binary File Text Extraction (Optional)

**Modified files**:
- `tools/learning-content-index.php` — add DOCX/PPTX/PDF handlers

**Deliverables**: Office documents and PDFs become searchable.

**Estimated effort**: 2–3 days (DOCX/PPTX straightforward via ZipArchive; PDF requires evaluating libraries)

---

## Risks and Mitigations

| Risk | Impact | Mitigation |
|------|--------|------------|
| Database grows too large (4–7 GB) | Slow queries, disk space | 10MB size guard, monitor DB size, can exclude CSS/JS if needed |
| Initial indexer takes too long | Blocks other scheduled tasks | `--batch` limits, delay between batches, run off-hours, spread over multiple nights |
| FTS5 tokenizer breaks URLs into fragments | URL search gives poor results | Use `file_links` table for URL search, not FTS5 |
| Encoding issues in old files | Garbled content, FTS indexing failures | Detect encoding with `mb_detect_encoding()`, convert to UTF-8, skip unreadable files |
| DOMDocument fails on malformed HTML | Indexer crashes | Use `@` error suppression + `LIBXML_NOERROR` (standard PHP pattern for legacy HTML) |
| Scanner and indexer run simultaneously | SQLite write contention | Schedule 30 minutes apart; WAL mode handles concurrent reads |
| Windows path separators break link resolution | Internal links not matched | Use existing `str_replace('\\', '/', ...)` normalization throughout |
| Large auto-generated HTML files | Blow up DB size and index | 10MB size guard skips these |

---

## Key Decisions

| Decision | Alternative considered | Rationale |
|----------|----------------------|-----------|
| Same database (not a separate DB) | Separate `learning_content.db` | Foreign keys to `files`, JOINs needed for search results |
| FTS5 external content mode | Regular FTS5 (stores content twice) | Reduces DB size by ~30%, content already in `file_contents` |
| Separate indexer tool (not part of scanner) | Integrate content reading into the scanner | Different I/O profiles; scanner stays fast; independent scheduling |
| No regex in web UI | Load SQLite regex extension | Adds deployment complexity; CLI search tool covers the use case |
| Porter stemmer tokenizer | Simple tokenizer | Better for English text search; "learning" matches "learned" |
| SHA-256 for change detection (not diffs) | Store previous content for diffing | Simple, low storage; diffs are expensive and rarely needed |
| DOMDocument for HTML link extraction | Regex parsing | No external dependency; handles malformed HTML; standard PHP |
| CSS/JS link extraction via regex | No extraction for these types | Regex is sufficient for URL patterns in non-HTML |

---

## Questions for Discussion

1. **Indexing priority**: Should we index all Tier 1 file types from the start, or begin with HTML only and add others based on need?
2. **Retention of change history**: How many months/years of content change history should we retain? Unlimited, or prune after N months?
3. **Broken link notifications**: Should broken links surface as a dashboard card only, or should the system actively notify someone (e.g., via email)?
4. **Search access**: Should the content search be superadmin-only (like the current inventory), or available to all authenticated users?
5. **Phase 4 priority**: How important is PDF/Office document search? Some courses may store their learning outcomes only in PPTX/DOCX files.
6. **Storage budget**: Is 4–7 GB of additional database growth acceptable on the server, or do we need to be more selective about what gets indexed?
