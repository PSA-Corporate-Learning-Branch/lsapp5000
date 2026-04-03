# Taxonomy Management

Navigate to **Admin > Taxonomy** to manage the three taxonomies used for course categorization. This requires admin (level 1) access.

![Taxonomy management page with topics, audiences, and delivery methods](../../screenshots/admin/taxonomy.png)

![Taxonomy management interface detail](../../screenshots/admin/taxonomy-management.png)

The three taxonomies are:

- **Topics** -- subject areas (e.g., "Diversity & Inclusion", "Leadership", "Technology")
- **Audiences** -- target learner groups (e.g., "All Employees", "People Leaders", "Senior Leaders")
- **Delivery Methods** -- how courses are delivered (e.g., "Classroom", "eLearning", "Blended", "Webinar")

Each taxonomy term has:

| Field | Description |
|-------|-------------|
| Name | Display name shown in dropdowns and filters |
| Description | Explanation of what the term covers |
| Slug | URL-friendly identifier (auto-generated from name) |
| Display Order | Controls the order terms appear in dropdowns and filter lists |

Admins can:

- **Add** new terms with name, description, and display order
- **Edit** existing terms
- **Reorder** terms by changing display order values
- **Delete** terms (only if no courses are using them)

Taxonomy changes take effect immediately across the application -- all course filter dropdowns, the course edit form, and the catalog sidebar reflect the current taxonomy terms.
