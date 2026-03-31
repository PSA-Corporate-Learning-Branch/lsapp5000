# Onboarding and Access Requests

## How Onboarding Works

When a user authenticates with their IDIR but does not yet have an account in the system, they are automatically redirected to an onboarding page. The page queries the demographic API to look up their name, email, position, organization, division, and branch.

## Corporate Learning Staff

Users whose `level2_division` is **Corporate Learning** are automatically approved. Their account is created immediately and they are redirected into the application. Their team assignment is set automatically based on their branch (see [People and Teams](../people-and-teams.md)).

## Other Users

Users from other divisions see their profile information and can click **Request Access**. Their request appears on the People page where admins can approve or deny it. See [Permission Levels](../permission-levels.md) for who can manage access requests.

## When the API is Not Configured

If the demographic API credentials have not been set up in [Settings](settings.md), users who are not in the system see a fallback message directing them to contact the Corporate Learning team.
