# Venues

Venues are reusable training locations assigned to classes. They are not linked directly to courses.

## Browsing Venues

Open **More > Venues** to view the location directory. Filter by region, city, or status, or search by name, address, city, or contact.

![Venues list](../screenshots/venues/venues-list.png)

Venue records can include:

- name and street address
- city (required) and region
- contact name, phone, and email
- cancellation policy
- union status
- active or inactive status

Inactive venues are marked **Inactive** in the list. They remain on historical classes but are hidden from class-assignment lists.

## Venue Details

Select a venue to view its status, contact information, and the classes held or scheduled there. The status badge under the venue name shows whether the venue is **Active** or **Inactive**, and an inactive venue also shows a notice at the top of the page.

## Adding a Venue

Admins can add venues. Open **More > Venues** and select **Add Venue**.

- **Venue name** and **City** are required. Pick a city from the suggestions or type a new one.
- **Region** is chosen from a fixed list: Southern Vancouver Island (VI), Northern Vancouver Island (NVI), Lower Mainland (LM), Southern BC (SBC), Central BC (CBC), and Northern BC (NBC).
- New venues start as **Active**, so they can be assigned to classes right away.
- A venue with the same name in the same city cannot be added twice.

## Editing a Venue

Admins can select **Edit Venue** at the top right of a venue's page.

Some older venues carry a region code that is not on the current list (for example `SVI`). That code is kept when you edit other details. You can switch it to a current region, but you cannot pick a different legacy code.

Editing a venue updates its contact block on class pages. Each class also keeps its own copy of the venue details from when it was set up, and editing the venue does not change those copies.

## Deactivating a Venue

Admins can select **Deactivate** on a venue's page when a location is no longer used. The venue stays on every past class but can no longer be assigned to new ones. Select **Reactivate** to make it available again. You can also change the status using the **Active** checkbox on the edit form.

Super users can permanently delete a venue with **Delete Venue…**, but only when no class references it. For a venue that has classes, deactivate it instead.

## Assigning a Venue

Select an active venue in the **Venue** section when editing a class.

## Related

- [Classes](classes.md)
- [Calendar and iCalendar Subscriptions](calendar.md)
- [Class Scheduling](class-scheduling.md)
- [Permission Levels](permission-levels.md)
