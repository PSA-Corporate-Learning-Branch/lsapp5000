Course Feed CSV to JSON Processing System

  Overview:
  Create a multi-stage data processing pipeline that merges two CSV files from the ELM (Enterprise Learning Management) system and transforms them into a JSON feed for course listings.

  Input Files:
  1. Keywords CSV (GBC_ATWORK_CATALOG_KEYWORDS.csv): Contains course keywords and metadata
    - Columns: Course Code, Keyword, Keyword Type ID
    - Special handling: Keywords with Type ID 1039 identify the Learning Partner
  2. Catalog CSV (GBC_LEARNINGHUB_SYNC2.csv): Contains full course details
    - Columns: Course Code, Course Name, Course Description, Delivery Method, Category, Learner Group, Available Classes, Link to ELM Search, Course Last Modified, Course Owner Org, Course ID, Short Name

  Processing Pipeline:

  Stage 1: Initial Processing (process.php)

  1. Parse both CSV files into associative arrays
  2. Filter courses by Learner Group (only include: "All Government of British Columbia Learners", "Excluded Managers", "Ministries - All")
  3. Merge keywords with courses by Course Code
  4. Extract Learning Partner from keywords (Type ID 1039)
  5. Map partner codes to full names (e.g., 'EMCR' → 'Emergency Management and Climate Readiness')
  6. Categorize course metadata by Short Name field:
    - "Audience" → separate field
    - "Group" → separate field
    - "Topic" → separate field
    - Others → concatenated into Categories
  7. Output intermediate CSV with columns: Course Code, Course Name, Course Description, Delivery Method, Category, Learner Group, Duration, Available Classes, Link to ELM Search, Course Last Modified, Course Owner Org, Course ID, Keywords, Group,
   Audience, Topic

  Stage 2: Course Synchronization (elm-course-sync.php)

  1. Compare intermediate CSV with existing course database
  2. For existing courses:
    - Update fields if changed
    - Set status to 'Active' if course is in feed
    - Update HUBInclude flag based on presence in feed
  3. For new courses:
    - Generate unique Course ID (timestamp-based)
    - Create URL slug from course name
    - Set default values for all fields
    - Convert partner names to IDs
  4. Handle course persistence:
    - Check HubIncludePersist flag for courses that should remain visible
    - Set HubIncludePersistState for active/inactive status
  5. Log all changes with timestamps

  Stage 3: JSON Feed Generation (feed-create.php)

  1. Read synchronized course CSV
  2. Filter courses where:
    - Status = 'Active'
    - HUBInclude = 'Yes'
    - LearningHubPartner is not empty
  3. Generate JSON Feed format:
    - Use JSON Feed 1.0 specification
    - Map CSV fields to JSON properties
    - Convert partner IDs back to names for display
    - Include persistence flags and messages
    - Generate registration URLs (ELM system or custom)
  4. Output formatted JSON file

  Key Features:
  - Partner name/ID bidirectional conversion
  - Course persistence (courses can remain visible even when removed from source)
  - Comprehensive change logging
  - Support for custom registration URLs
  - Delivery method normalization (e.g., 'Moodle', 'Virtual' → 'eLearning')
  - HTML entity decoding and text sanitization
  - UTF-8 encoding handling
  - Slug generation for course URLs

  Output:
  JSON file following JSON Feed 1.0 spec with course items containing: id, title, summary, content_text, delivery_method, keywords, audience, topic, learning_partner, platform, author, dates, tags, registration URL, and persistence settings.