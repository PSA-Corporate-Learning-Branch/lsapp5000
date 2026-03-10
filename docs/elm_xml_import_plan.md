# Plan: ELM XML Catalog Import Integration for LSApp

## Executive Summary

LSApp already manages the full lifecycle of course and class data that administrators then manually re-enter into PeopleSoft ELM through its UI. ELM 9.2 provides a **Catalog Import** feature that accepts **PeopleSoft XML Format** files to create courses and classes programmatically. This plan adds an XML export feature to LSApp that generates files ELM can directly import, eliminating thousands of manual clicks.

---

## Phase 0: Discovery & Preparation (prerequisite)

Before any code is written, you need artifacts from your ELM instance that cannot be obtained from documentation alone.

### 0.1 — Export a reference XML file from ELM

- Use the **Content Export** page already available at `LM_CNT_TMPL.LM_CT_EXPORT.GBL`
- The form exports one class at a time (select Course, Delivery Method Type, Class, then Download)
- Export 3-5 classes across different delivery method types (Classroom, Webinar, Blended) and different courses
- These files become your ground-truth templates — the exact XML structure, tag names, field names, and hierarchy your specific ELM instance expects
- Also check under **Catalog** in the nav menu — this is where **Catalog Import** should live for re-importing generated files

### 0.2 — Derive the XML schema from exported files

> **Note:** The Oracle documentation references an "Integration Interfaces > XML Schema Utility" menu for generating XSD schemas, but this is a PeopleTools administrator-level function and is **not available** in the standard ELM administrator menu. Your ELM instance's nav menu does not include this option.

**Alternative approach — reverse-engineer the schema from exports:**

- Export 3-5 courses of **different delivery method types** (Classroom, Webinar, Blended) using the Content Export page you already have access to (`LM_CNT_TMPL.LM_CT_EXPORT.GBL`)
- Compare the exported XML files to identify the common structure, required elements, and type-specific variations
- Document the element hierarchy, data types, and allowed values into a local reference schema
- If a formal XSD is needed for automated validation, ask your PeopleTools administrator (who has access to Application Designer) to generate one, or construct one manually from the exported samples

### 0.3 — Identify your ELM class template

- Check which **Class Template** is configured (likely the delivered "Full Course & Class Template")
- Document which fields are visible, required, and have defaults
- Any required field that is hidden without a default will cause the import to fail silently (Oracle Doc ID 2614464.1)

### 0.4 — Build a field mapping document

Map LSApp's fields to ELM's XML element names using the exported reference files:

| LSApp Field | ELM XML Element (likely) | Notes |
|---|---|---|
| `courses.CourseName` | `LM_CI_DESCR` or similar | Confirm from export |
| `courses.CourseDescription` | TBD | May need HTML stripping |
| `courses.ELMCourseID` | `COURSE_ID` | Existing ELM ID — critical for updates |
| `courses.Method` / `delivery_method_id` | `DELIVERY_METHOD` | Needs value mapping |
| `courses.MinEnroll` | `MIN_ENROLL` | Direct numeric |
| `courses.MaxEnroll` | `MAX_ENROLL` | Direct numeric |
| `classes.ClassID` | `CLASS_NBR` or `SESSION_NBR` | Confirm from export |
| `classes.StartDate` | `START_DT` | Format: YYYY-MM-DD |
| `classes.EndDate` | `END_DT` | Format: YYYY-MM-DD |
| `classes.StartTime` | `START_TIME` | Format: HH:MM:SS |
| `classes.EndTime` | `END_TIME` | Format: HH:MM:SS |
| `classes.VenueName` / `VenueID` | `FACILITY_ID` | Needs ID mapping to ELM facility IDs |
| `classes.Status` | `CLASS_STATUS` | Needs value mapping (Active/Inactive/Pending) |
| `classes.Enrolled`, `Waitlisted`, etc. | Various enrollment fields | May be read-only in ELM |
| `classes.DeliveryMethod` | `DELIVERY_METHOD` | Webinar/Classroom/Blended/eLearning |

**Critical mapping issues to resolve:**

- **Facility IDs**: LSApp stores venue names/addresses; ELM uses `FACILITY_ID` codes. You'll need a lookup table mapping `venues.VenueID` to ELM facility IDs.
- **Delivery method codes**: LSApp values (Webinar, Classroom, Blended, eLearning, Curated Pathway) need to map to ELM's internal codes.
- **Instructor IDs**: ELM uses `EMPLID` for instructors; LSApp uses `IDIR`. A mapping is needed.

---

## Phase 1: Data Model Extensions

### 1.1 — Add ELM identifier columns

Add columns to store ELM-specific identifiers that don't currently exist:

- `classes.ELMClassID` — the ELM class/session number for existing classes
- `venues.ELMFacilityID` — map venues to ELM facility codes
- `people.EMPLID` — map IDIR-based people to ELM employee IDs
- `delivery_methods.elm_code` — map delivery method names to ELM codes

### 1.2 — Add an ELM export tracking table

```sql
CREATE TABLE elm_exports (
    export_id INTEGER PRIMARY KEY AUTOINCREMENT,
    export_type TEXT NOT NULL,          -- 'course', 'class', 'both'
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    created_by TEXT,
    file_path TEXT,                      -- path to generated XML
    status TEXT DEFAULT 'generated',     -- 'generated', 'downloaded', 'imported', 'error'
    items_count INTEGER,
    notes TEXT
);
```

### 1.3 — Add an export items detail table

```sql
CREATE TABLE elm_export_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    export_id INTEGER NOT NULL,
    course_id TEXT,
    class_id TEXT,
    action TEXT NOT NULL,                -- 'create', 'update'
    status TEXT DEFAULT 'pending',       -- 'pending', 'exported', 'confirmed'
    FOREIGN KEY (export_id) REFERENCES elm_exports(export_id),
    FOREIGN KEY (course_id) REFERENCES courses(CourseID),
    FOREIGN KEY (class_id) REFERENCES classes(ClassID)
);
```

---

## Phase 2: XML Generation Engine

### 2.1 — Create `tools/elm-xml-export.php`

A PHP class/function library that generates PeopleSoft XML Format files. Structure:

```
tools/
  elm-xml-export.php          — Core XML generation logic
  elm-field-mapping.php       — Field mapping configuration (LSApp fields → ELM XML elements)
  elm-value-mapping.php       — Value translations (e.g., "Webinar" → ELM code)
```

The XML generator must:

- Use PHP's `DOMDocument` for well-formed XML output
- Follow the PeopleSoft rowset-based message structure:

```xml
<?xml version="1.0"?>
<root>
  <FieldTypes>...</FieldTypes>
  <MsgData>
    <Transaction>
      <LM_RECORD class="R">
        <FIELD>value</FIELD>
        <PSCAMA class="R">
          <AUDIT_ACTN>A</AUDIT_ACTN>
          <LANGUAGE_CD>ENG</LANGUAGE_CD>
        </PSCAMA>
      </LM_RECORD>
    </Transaction>
  </MsgData>
</root>
```

- Include `AUDIT_ACTN` values: `A` (add), `C` (change), `N` (no change) to control create vs. update behavior
- Validate against the reference schema derived in Phase 0.2 before writing the file

### 2.2 — Support two export modes

**New Course + Classes**: For courses with `Status = 'Requested'` or newly created courses that don't yet have an `ELMCourseID`. Generates XML with `AUDIT_ACTN=A`.

**Add Classes to Existing Course**: For courses that already have an `ELMCourseID` and need new class sessions. The course element uses `AUDIT_ACTN=N`, child class elements use `AUDIT_ACTN=A`.

### 2.3 — Handle known ELM quirks

- Some fields (Education Units, eSignature Required, Mark Completion by Learner/Manager, Name, URL) are not populated after import even with the Full template — document these as "must set manually after import"
- HTML in `CourseDescription` may need stripping or converting to plain text depending on ELM's field handling
- Date formats must match PeopleSoft's expected format (typically `YYYY-MM-DD`)

---

## Phase 3: UI Integration

### 3.1 — Export page at `elm-export/index.php`

A new page (linked from the admin/sync area) that lets administrators:

1. **Select courses/classes to export** — filter by status, date range, whether they already exist in ELM
2. **Choose export type** — New courses, New classes for existing courses, or Both
3. **Preview** — Show a summary of what will be in the XML (course count, class count, any validation warnings)
4. **Generate & Download** — Produce the XML file and offer it for download
5. **View export history** — List of past exports with status tracking

### 3.2 — Course view integration

On `course_view.php`, add an indicator/section showing:

- Whether the course has an ELMCourseID (already in ELM)
- A quick-action link to export this course's pending classes to XML
- Last export date if applicable

### 3.3 — Class detail integration

On `class_detail.php`, show:

- Whether this class has been exported to ELM
- Export status (generated / downloaded / confirmed imported)

### 3.4 — Validation warnings

Before generating XML, warn about:

- Classes missing required fields (dates, venue, delivery method)
- Venues without ELM Facility ID mappings
- Instructors without EMPLID mappings
- Courses without ELMCourseID when doing class-only export

---

## Phase 4: Change Request Integration

### 4.1 — Connect to existing workflow

The `classes_changes` table tracks service requests. Extend this so that:

- When a change request of type "Schedule Change" or "New Course Request" is approved, it can trigger XML generation
- The export page can filter by "approved change requests not yet exported"
- After export, the change request status updates to reflect "Exported to ELM"

### 4.2 — New change request category

Add an "ELM Export" category to `courses_changes_categories` for tracking export-specific issues or requests.

---

## Phase 5: Validation & Testing

### 5.1 — Validate generated XML

Validate generated XML before offering it for download:

- If a formal XSD was obtained (via PeopleTools admin or manually constructed), use PHP's `DOMDocument::schemaValidate()`
- Otherwise, validate structurally: check that the generated XML matches the element hierarchy, tag names, and data formats observed in the Content Export reference files from Phase 0.2
- At minimum, verify well-formedness, required elements are present, date/time formats match, and `AUDIT_ACTN` values are correct

### 5.2 — Test with ELM sandbox

- Export a small batch (1-2 courses with 2-3 classes each)
- Import via ELM's **Enterprise Learning > Catalog > Catalog Import** page
- Compare imported data field-by-field against LSApp's data
- Document any fields that don't transfer correctly

### 5.3 — Iterative field mapping refinement

Based on sandbox testing, refine the field mappings and value translations until imports are clean.

---

## Risks & Considerations

| Risk | Impact | Mitigation |
|---|---|---|
| PeopleSoft XML format is proprietary and not publicly documented | Can't build the generator from docs alone | Phase 0 exports from your ELM instance provide the exact format |
| ELM template configuration affects which fields import | Fields may be silently dropped | Document your template's visible/required fields in Phase 0.3 |
| Venue/instructor ID mapping is manual | Incomplete mappings cause import failures | Build validation that blocks export if mappings are missing |
| ELM version upgrades may change XML format | Breaks the export | Keep the field mapping in a separate config file for easy updates |
| One-way integration only (app → ELM) | No confirmation that ELM import succeeded | Phase 4 adds manual status tracking; future phases could add ELM-to-app sync |
| Enrollment data is read-only in ELM imports | Can't pre-populate enrollment counts | Only export scheduling/definition data, not enrollment state |

---

## Recommended Order of Work

1. **Phase 0** first — everything depends on having the real XML structure from your ELM instance
2. **Phase 1** — quick schema changes to support the feature
3. **Phase 2** — the core XML generator, testable via CLI
4. **Phase 5.2** — test in ELM sandbox before building UI
5. **Phase 3** — UI only after the generator is proven to work
6. **Phase 4** — workflow integration last, as it's an optimization

The critical path is **Phase 0**. Without the exported XML reference files and XSD schema from your specific ELM instance, the XML structure would be guesswork. Having ELM administrators export a few courses should be the very first step.

---

## Reference Documentation

- [Understanding Class Templates](https://docs.oracle.com/cd/F31382_01/elm92pbr21/eng/elm/aelm/concept_UnderstandingClassTemplates.html)
- [Creating Multiple Classes Using a Template (Catalog Import Process)](https://docs.oracle.com/cd/E40059_01/elm92pbr0/eng/elm/aelm/task_CreatingMultipleClassesUsingATemplate_CatalogImportProcess.html)
- [Understanding Third Party Integration](https://docs.oracle.com/cd/E40059_01/elm92pbr0/eng/elm/aelm/concept_UnderstandingThirdPartyIntegration-3d7d29.html)
- [Understanding the XML Schema Utility](https://docs.oracle.com/cd/F95750_01/elm92pbr24/eng/elm/ecil/UnderstandingtheXMLSchemaUtility-b07e90.html) *(PeopleTools admin access required — not available in standard ELM admin menu)*
- [ELM 9.2: Full Course Class Template Missing Fields (Oracle Doc ID 2614464.1)](https://support.oracle.com/knowledge/PeopleSoft%20Enterprise/2614464_1.html)
- [ELM 9.x: How to Use Catalog Import Process? (Oracle Doc ID 1066023.1)](https://support.oracle.com/knowledge/PeopleSoft%20Enterprise/1066023_1.html)
