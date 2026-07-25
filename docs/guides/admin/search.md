# Global Search

The global search at `/search.php` uses SQLite FTS5 full-text search across People, Courses, Partners, Partner Contacts, Change Requests, Course Guidance, and Venues. (Classes are not searched.)

![Search results showing matches across courses, people, and classes](../../screenshots/search/search-results.png)

Access search from:

- The **search bar** on the dashboard
- Direct navigation to `/search.php`

## How Search Works

- Results are ranked by **BM25 relevance** -- the most relevant matches appear first
- Search works across **course names, descriptions, topics, and keywords**; **people names and IDIRs**; and **class details**
- Results are grouped by type (people, courses, partners, and the rest) with counts
- Click any result to navigate to the detail page

## Tips for Effective Searching

- **Use specific terms** -- "leadership development" will return more relevant results than "learning"
- **Try different variations** -- if a name search does not find results, try the IDIR or a partial name
- **Clear filters first** -- if searching from the course catalog, clear any active filters before searching to avoid confusion about which filters are applied
