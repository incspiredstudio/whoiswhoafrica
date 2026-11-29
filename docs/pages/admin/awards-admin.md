# Awards admin

How staff run the awards from the admin. The Awards menu has four screens: Nominations (the list, where staff open or close nominations, set each nomination's stage (Nominated or Winner) and status (Live or Not live), and remove nominations), Add to nominations, Award categories and Award groups. Judging and scoring happen offline; the site records only the outcome.

## Who does what

| Work | Screen | Capability | Default roles |
|---|---|---|---|
| Add, rename, reorder and remove categories | Award categories | `wiw_manage_awards` | Editor, Administrator |
| Add, rename, reorder, archive and restore award groups | Award groups | `wiw_manage_award_groups` (fixed) | Administrator |
| Open or close nominations | Nominations (the "Nominations page" switch) | `wiw_toggle_nominations` (fixed) | Administrator; Editors see the state read-only |
| Add a profile to the nominations | Add to nominations | `wiw_manage_awards` | Editor, Administrator |
| Set stage and status, remove, send nomination and winner emails | Nominations, Nomination detail | `wiw_manage_awards` | Editor, Administrator |

There is no separate Feature flag screen and no separate Shortlist and winners page. Both were folded into Nominations (REQ-267, D-065).

## Award categories

This screen holds the categories, and nothing else (REQ-266).

- Every category is in one list, with an **Award group** column. Tabs above the list (All, then one per group with its number of categories) show one group at a time.
- One **Add a category** form takes the category name and its **Award group** (active groups only; on a group's tab, that group is chosen already).
- Categories belong to the award groups. The site starts with five: Leadership and Public Impact, Entrepreneurship and Business, Technology and Innovation, Professional Excellence, and Industry and Institutional Recognition.
- Staff add a category, rename it, change its order and remove it. A new category goes into an active group. A category inside an archived group cannot be restored until the group is restored.
- Each category's Nominations count links to the Nominations list filtered to that category.
- **A category that has nominations cannot be removed.** Rename it instead, or move its nominations first.
- Every change is written to the audit log.
- The public Awards pages, the Nominate guidance and the home marquee read the categories from here, so changing a category needs no page edit.
- The eligibility text and the judging-criteria text are not settings. They are fixed page copy, edited in the page editor like any other page (REQ-260, REQ-200).

## Award groups (Administrator)

Groups are data, not code. An Administrator (`wiw_manage_award_groups`, fixed) manages them on their own **Award groups** screen under Awards, also linked as "Manage award groups" from the Award categories title. Editors do not see the screen or the link; they keep managing the categories. Each group's number of current categories links to its tab on Award categories.

- **Add** a group: it goes last. Its short key (slug) is made from the name once and never changes, so its categories and links keep working after a rename.
- **Rename** a group in place, and move it **Up** or **Down**. Public pages show the active groups in this order.
- **Archive** a group to take it off the public pages and stop new categories going into it. **A group that still has current (not archived) categories cannot be archived.** Archive its categories first; until then the screen says so instead of offering the button. **Restore** brings an archived group back.
- Every change, and every refused archive, is written to the audit log with the group's key and names only.
- The groups have their own table. The database update creates it and fills it with the five starting groups under their existing keys (migration 2026112720), so existing categories keep their group. Until the update has run, the site keeps showing the five starting groups, and the screen says groups can be changed once the update has run.

## The Nominations screen

One screen runs the awards.

### Nominations page: Open / Closed

There is one feature flag in the whole system: Nominations (REQ-194, D-037).

- It is a switch at the top of the Nominations screen, and it defaults to off.
- An Administrator turns it on or off with one click; no reason is asked. Every change records who and when in the audit log. No approval reference is needed.
- **Open:** the Nominate page and the menus show the nomination form.
- **Closed:** they show "Nominations are closed", with links to the nominees or winners once those are published. There is no "tell me when nominations open" sign-up (REQ-259, D-059).
- An Editor sees the current state but cannot change it.

## Add to nominations

Staff can add a nomination themselves (REQ-267) on the **Add to nominations** screen under Awards, also opened by the **Add to nominations** button at the top of the Nominations list.

1. In **Find a profile**, type two or more letters of the name. Matching profiles appear under the box as you type, without the page reloading: at most ten, each with its type, country and review state (Public or Not reviewed). A status line read by screen readers says how many matched.
2. Choose one with the up and down arrow keys and Enter, or click it. Escape closes the list. The chosen profile shows as a small card with its picture, name, type, country and review state, and a **Change** link to pick another.
3. Choose the **Category**. The list is grouped by award group. Add an optional note and Contact email.
4. Choose **Add to nominations**. The Nominations list opens with the new row highlighted. A refusal comes back to this screen with its reason.

Messages appear in the form as you go:

- "This profile is not reviewed yet; it can be nominated but cannot go Live until a reviewer approves it."
- "Already nominated in this category." The site also refuses a second nomination of the same profile in the same category.
- When nothing matches: "No existing profile matches" and, for staff who may add profiles, a **Create profile** link. It opens Directory > Add profile with the name filled in, then comes back here with the new profile already chosen.

Without JavaScript the search box still works: it searches when submitted, and the matches come back as a list to choose from.

There are no free-text names. The **Contact email** is where the nomination and winner emails go. When you pick a profile it fills itself in: first from the profile's **claimed owner** (the owner account made when a claim was approved), otherwise from the profile's private **contact email** (Add profile and Edit profile), with a note saying which. You can change it or leave it empty. The claim form's own email is not used; it is kept only while the claim is open. The Contact email it is shown only to staff, never public, and never appears in exports or logs. Retention treats it as personal data (PII catalogue, `whoiswho-core/config/pii.php`). If the person or organisation has no profile yet, create the profile first. A pending-review profile can be added but cannot be set Live until it is reviewed (REQ-226).

### The list, filters and counts

- **Filters:** stage, status, **award group**, category and source. The category list is grouped by award group, and each category shows how many nominations it has under the other filters, for example "Startup of the Year (3)". Choosing a group narrows the category list to that group.
- Under the filters, a short summary gives the number of nominations and each category that has some, as links that filter the list to it.
- **Nominated by** (staff only, for users with `wiw_manage_awards`): for a public-form nomination, the nominator's name and email, marked Verified once they confirmed it; for a staff-added one, the staff member who added it. It is never public and never in a log or audit entry. The Contact email is never shown in the list.
- The row actions are **Details** and **Remove**. Stage and status are set in the row itself (below). The bulk actions stay: Set stage, Set status, Remove, Send nomination email and Send winner email.

### Stage and status

Every nomination has two settings, and nothing else. Each row has a **Nominated / Winner** control and a **Live** switch. One click saves, without a reload, and the result or the refusal (for example "A nomination cannot go live until its profile has been reviewed") shows in the row. Without JavaScript the same click posts the form, and the screen comes back with the row highlighted.

| Setting | Values | Meaning |
|---|---|---|
| Stage | Nominated, Winner | Nominated is the default. Staff switch to Winner once the offline judging has decided. |
| Status | Live, Not live | Not live is the default. Live puts it on the public site. |

- A Live nominee shows on the Nominees page. A Live winner shows on the Winners page. A Not live nomination shows nowhere. There is no separate announcement step: Live plus Winner is what shows.
- Each change records the staff member who made it and is written to the audit log (REQ-202). Nothing depends on a score; judging happens offline.
- **Remove** deletes a nomination after a confirmation, and is audited. It replaces the old Ineligible and Declined stages.
- **Send nomination email** is offered on a nomination that has a Contact email. The email carries no link and asks nothing of the nominee. Each send records who sent it and when, and the audit entry holds no address (REQ-268).
- On a winner row, **Send winner email** goes to the same Contact email and is recorded the same way.

### Where nominations come from

1. **The public form.** Anyone may nominate, with no account. The nominator's email is verified by a single-use link (REQ-196, REQ-233). Submissions are rate-limited and checked for duplicates. There is no public voting. The nomination lands Nominated and Not live.
2. **Staff.** Add to nominations, above, creates the same kind of nomination.

The site does not email the nominee or ask for their consent. A nominee who objects uses Request removal, which hides the nomination and adds them to the suppression list (REQ-147, REQ-207).

### Making a nomination public

1. Check the profile behind it is reviewed. A pending-review profile cannot be set Live (REQ-226).
2. Switch the status to Live. The nominee page is built from the reviewed profile and its sourced facts (REQ-198).
3. When the offline judging has decided, switch the stage to Winner. The Winners page then lists it.

Nothing is visible to visitors until you set it Live. Publicly there are only nominees and winners (D-055). The winners page plays a short confetti animation when it loads.

## Safeguards

- Payment never affects nominations or winners. There is no data path from commercial records into nominations, stages or winners (REQ-183, REQ-199).
- Each stage or status change records who made it, and every action is written to the audit log.
- Exports of nominations need `wiw_export_data`, which stays with the Administrator (REQ-031).

## WordPress native or custom

| Part | Status |
|---|---|
| Nominations, stage and status, the toggle | Custom plugin |
| Award categories | Custom plugin screen |
| Awards pages | Theme and content |

## Acceptance criteria

- [ ] An Editor or Administrator can add, rename and reorder a category, and the change shows on the Awards page, the Nominate guidance and the home marquee without a page edit.
- [ ] Removing a category that has nominations is refused with a message; removing an empty category works. Both are audited.
- [ ] An Administrator can add, rename, reorder, archive and restore an award group. An Editor cannot, and does not see the Award groups screen. A group with current categories cannot be archived. Every change and every refusal is audited. Public pages show the active groups in their order.
- [ ] A site that has not run the database update still shows the five starting groups.
- [ ] Each category's Nominations count links to the Nominations list filtered to that category.
- [ ] The Nominations screen shows a "Nominations page: Open / Closed" toggle. An Administrator can change it and the change is audited with who, when and an optional reason. An Editor sees the state but the control is read-only.
- [ ] There is no Feature flag screen and no Shortlist and winners page in the menu.
- [ ] "Add to nominations" offers only existing profiles; there is no free-text name field. The new nomination is linked to the chosen profile and category.
- [ ] The profile search is a type-ahead combobox with no page reload: up and down arrows, Enter and Escape work, a live region gives the number of matches, and at most ten results come back with only id, name, type, review state, country and picture. The search needs `wiw_manage_awards` and a nonce.
- [ ] The picked profile shows as a card with Change. The form warns when the profile is not reviewed yet and when it is already nominated in the chosen category, and a second nomination in the same category is refused.
- [ ] The Nominations list filters by award group, the category select is grouped with counts, and the Nominated by column shows the nominator or the staff member, to staff with `wiw_manage_awards` only.
- [ ] Stage and Live save in one click from the row, and a refusal shows in the row. The screen works at 360 px and 1280 px and passes axe.
- [ ] A staff member can set a nomination's stage to Nominated or Winner and its status to Live or Not live without any score, and each change shows the approver in the audit log.
- [ ] A new nomination starts Nominated and Not live.
- [ ] "Add to nominations" has an optional Contact email that is staff-only: never on a public page, in an export or in a log.
- [ ] "Send nomination email" appears only when a Contact email exists, records who sent it and when, and the audit entry has no address. The winner email uses the same address. A nomination cannot be set Live for a pending-review profile.
- [ ] A Live nominee appears on the Nominees page, a Live winner on the Winners page, and a Not live nomination appears nowhere.
- [ ] Removing a nomination asks for confirmation and is audited. There is no Ineligible, Declined, Shortlisted or Finalist stage.
- [ ] No Awards screen or export shows payment, subscription, sponsorship or customer data.
