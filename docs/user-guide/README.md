# HudumaDesk user guide

HudumaDesk is a help desk for Kenyan businesses. Customers, guests and
staff send requests through a simple web form. Your team picks them up,
replies, and closes them on time. Everyone can see where each request
stands.

Pick the guide that fits what you do:

| You are… | Read this |
| --- | --- |
| Someone asking for help (a customer, guest or staff member) | [Sending and tracking a request](requesters.md) |
| An agent who works on tickets | [Working on tickets](staff.md) |
| A workspace owner or admin who sets things up | [Running your workspace](admins.md) |
| The person who runs the HudumaDesk server | [Platform operators](operators.md) |

## Words used in this guide

- **Workspace**: one business on HudumaDesk, with its own staff, tickets
  and settings. Jamii Fresh Supermarkets and Pwani Beach Resort in the
  pictures are two demo workspaces.
- **Ticket**: one request for help, with a reference such as `HD-000028`.
- **Requester**: the person who asked for help. They never need an account.
- **Agent**: a staff member who works on tickets.
- **Team**: a group of agents, such as IT or Housekeeping. Each category of
  request goes to one team.
- **Due time**: when the ticket should be resolved. It comes from the
  priority: urgent 4 hours, high 8 hours, normal 24 hours, low 72 hours.

## Ticket statuses

| Status | Meaning |
| --- | --- |
| Open | New. Nobody owns it yet. |
| Assigned | Someone owns it but has not started. |
| In progress | Someone is working on it. |
| Pending | Waiting for the requester to answer. |
| Resolved | Fixed. The requester can still reply if it is not. |
| Closed | Finished. Staff can reopen it if needed. |

## About the pictures

The pictures come from the demo data (`php hd demo:seed-kenya`) and are
taken automatically by `tests/ui/screenshots.mjs` on a laptop screen and a
phone screen. To refresh them, run the **UI screenshots** workflow in
GitHub Actions with **publish_images** ticked. Names, emails and phone
numbers in them are made up.
