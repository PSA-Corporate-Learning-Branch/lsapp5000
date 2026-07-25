# Development Partners

This guide covers the **Development Partners** area at `/partners-development/`. These are organizations that helped build course content or provided development support.

## What This Area Is For

Use Development Partners to:

- maintain a reusable directory of development organizations
- link those organizations to courses
- filter and review partner records by type or status

This is separate from [Partners](partners.md), which is the corporate partner approval workflow.

## Access

- browse: authenticated users
- create, edit: admin actions; **delete is Super-only** (via the shared delete harness, registry `min_role` 2)

## Common Tasks

### Add a development partner

1. Open `/partners-development/`
2. Click **Add Partner**
3. Enter the partner’s name and metadata
4. Save

### Edit a partner

You can update:

- name
- type
- status
- contact details
- description

### Delete a partner

Deleting a development partner is not blocked by course links — the `courses_development_partners` rows cascade away on delete (the courses themselves are untouched).

## Relationship to Courses

Development partners appear on course detail and course edit pages as organizations involved in building or maintaining the content. They are not the same as delivery partners or learning partners.

## Troubleshooting

### Delete is blocked

This usually means the partner is still linked through `courses_development_partners`. Remove those links from affected courses first.

### A development partner should really be a learning partner

Move the record into the [Partners](partners.md) workflow instead of keeping it here. The two concepts are operationally different.

## Related

- [Partners](partners.md)
- [Courses](courses.md)
