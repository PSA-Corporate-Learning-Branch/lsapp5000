# ELM synchronization requirements

See [Data Sync](../docs/guides/data-sync.md) for the active CSV workflow.

Source inputs: `GBC_LEARNINGHUB_SYNC2.csv`, `GBC_ATWORK_CATALOG_KEYWORDS.csv`, and
`GBC_CURRENT_COURSE_INFO.csv`. The course intermediate is
`intermediate_courses.csv`. Public LearningHub JSON output schemas are unchanged.

The JSON cutover is paused pending authentication fixes. Its reader and automation
package remain available for future work, but the new Actions sync job is disabled.
The UI and CLI consume CSV even if JSON exports or a JSON batch manifest remain
in storage. No database migration or storage cleanup is required.
