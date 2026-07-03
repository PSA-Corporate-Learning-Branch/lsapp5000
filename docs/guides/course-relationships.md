# Course Relationships

Course relationships are typed links between two courses that describe how they
connect — for example, that one course should be taken before another, or that
several courses belong to the same series. They appear in the **Related Courses**
panel on a course's detail page.

## Relationship types

Two relationship types ship by default:

| Type | Directionality | How it reads |
|------|----------------|--------------|
| **Prerequisite** | Directional | One course is a prerequisite *for* the other. On the earlier course it shows as "Prerequisite for X"; on the later course it shows as "Prerequisite: Y". |
| **Series** | Symmetric | The two courses belong together as a set. It reads the same way on both courses, with no direction. |

**Directional** relationships have a distinct meaning on each side (a "before" and
an "after"). **Symmetric** relationships mean the same thing on both courses, so a
single link is stored once and shown identically on each.

## Adding and removing links

On a course's detail page, use the **Related Courses** panel to link another
course and choose the relationship type. Removing a link removes it from both
courses. If either course is deleted, its relationship links are removed
automatically.

## Notes

- A course cannot be related to itself.
- The set of relationship types is a taxonomy; admins can extend it, and each new
  type is either directional or symmetric.
