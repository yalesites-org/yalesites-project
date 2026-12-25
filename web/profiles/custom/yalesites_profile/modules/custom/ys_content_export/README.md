# YaleSites Content Export

Adds an **Export to CSV** action to each Manage Content admin page (Manage
Pages, Posts, Events, Profiles, Resources) and to the **People** page. The
export downloads a spreadsheet of whatever list the admin is looking at, so
they can review, audit, or share it offline.

## For admins: Manage Content

On any Manage Content page (e.g. `admin/content/manage-pages`) use the **Export
to CSV** button. The file opens in Excel, Numbers, or Google Sheets and
includes one row per item with these columns:

- **Title**, **URL** (path alias), **Published** (Yes/No), and
  **CAS Protected** (Yes/No — whether the item requires CAS login)
- The type's date column, immediately after Title — **Publish Date** (Posts),
  **Dates** (Events), **Resource Publication Date** (Resources). Other types
  have no date column.
- **Tags**, **Audience**, **Custom Vocab** (on every type)
- The type's category column — **Category** (Pages, Posts), **Event Category**,
  **Resource Category** — or **Affiliation** (Profiles)
- Events only: **Start** and **End** after Dates, and **Description**,
  **Location Details**, **Event Experience**, **Event Website**, **Event
  Website Text**, **Ticket Cost**, **Ticket Registration URL** and **Stream
  URL** at the end — the columns, and headers, the Event CSV import reads
- Profiles only: **Display Name**, **First Name**, **Last Name**, **Honorific
  Prefix**, **Pronouns**, **Position**, **Subtitle**, **Department**,
  **Email**, **Telephone**, **Address**, **Teaser Title** and **Teaser Text**
  at the end — the columns, headers and order of the Profile CSV import
  template
- **Updated** and **Last Updated By**, as the last two columns on every type

Taxonomy cells list every applied term, separated by ", " (matching the on-screen
columns).

With those columns a Manage Profiles export holds every column of the Profile
CSV import template, so the file passes the importer's checks unedited. Three
template columns are already in the row: **Affiliation**, **Audience** and
**Tags**. The template's **Custom Vocabulary** is the **Custom Vocab** column,
which the importer also reads. **Display Name** repeats **Title**, because the
importer requires that header. The importer reads Display Name and ignores
Title, so rename a profile in Display Name. **Subtitle**, **Address** and
**Teaser Text** are written as plain text, the way the importer saves them. A
line break stays a line break, a new paragraph becomes a blank line, and bold
or italic is dropped. A profile field with no value exports an empty cell. A
profile saved with no name and nothing else has an empty title, so its row has
only URL, Published and CAS Protected filled in; the importer skips that row.

The importer can only create profiles. With **Skip duplicates** on, a row whose
Email matches an existing profile is skipped. A row with no Email is never
matched, so importing an export back into the same site creates a second copy
of each profile that has no email. Updating existing profiles from a file is
yalesites-org/YaleSites-Internal#2185.

The Events **Dates** cell lists _every_ occurrence of the event, oldest first,
separated by ", " — so a recurring series shows all of its dates, where the
on-screen Date column shows only the first and last. Dates render in the site's
timezone, and an all-day occurrence reads "(All day)" rather than a 12:00 am to
11:59 pm range. **Resource Publication Date** is the same `YYYY-MM-DD` shown on
the Manage Resources screen, and **Publish Date** is a post's publish date in
the same format — the format, and the header, the Post CSV import reads. An
item with no date exports an empty cell.

**Updated** and **Last Updated By** hold the same values as the Manage screen's
columns of the same name. **Updated** is written as `YYYY-MM-DD HH:MM` on a
24-hour clock in the site's timezone (the screen's "10/07/2026 - 11:14" exports
as "2026-10-07 11:14"), so a spreadsheet sorts it as a date. **Last Updated
By** is the name of the person who last saved the item. It is empty if that
account no longer exists, and reads "Anonymous" if the account was cancelled
with its content reassigned to Anonymous.

Note that a cell holding many dates cannot be sorted as a date in a spreadsheet;
that trade-off was accepted in favour of showing every occurrence.

**Start** and **End** give the event's _first_ occurrence as `YYYY-MM-DD HH:MM`
in the site's timezone, or the date alone for an all-day occurrence, which the
Event CSV import reads back as all day. A recurring series exports its first
date only there; the Dates cell still lists them all. Links to pages on the
same site are written as the path (`/events/register`) rather than the
`internal:` or `entity:` form Drupal stores.

The export reflects the same items you see in the Manage view — including
any filters or search you have applied — and both published and unpublished items,
subject to your access. A filter value that no longer exists, such as a deleted
category kept in a bookmarked link, makes the Manage view show an error and no
items, so the export has no items either.

The last row of the file reports how many rows were exported, for example
"Export complete: 48 of 50 rows exported (1 failed, 1 skipped)". If that row is
missing, the download was cut short. A row that fails to build is replaced by a
placeholder naming the item ("Export failed for node 123") and logged under
`ys_content_export` in the site log. If a batch of items cannot be loaded, it
is logged and counted as failed in that last row. Items you may not view are
skipped.

## For admins: People

On the People page (`admin/people`) use the **Export to CSV** button, next to
the Add user actions. It is available to anyone who can open the page, and it
exports the accounts matching the filters and search currently applied on
screen. A filter value that no longer exists, such as a deleted role kept in a
bookmarked link, matches no accounts, so the file holds only the header row.
One row per account, with these columns:

- **NetID** — the account username. Accounts here are provisioned from CAS, so
  that username is the person's NetID, and the column is headed the way admins
  refer to it; the on-screen column calls it "Username". An account saved
  without one exports its display name rather than a blank cell.
- **Name** — first and last name, as the on-screen Name column shows them.
- **Status** — Active or Blocked.
- **Roles** — every role on the account, separated by ", ", matching the
  on-screen column. An account with no role beyond the implicit
  "authenticated" exports an empty cell.
- **Member since** and **Last access** — exported as `YYYY-MM-DD` dates rather
  than the relative text ("3 years 2 months", "1 week ago") shown on screen,
  because a spreadsheet can sort a date and cannot sort that text. The screen's
  "Member for" column is headed **Member since** here, since the cell holds a
  join date rather than a duration. An account that has never logged in exports
  an **empty** Last access cell, not 1970-01-01.

Dates render in the site's timezone.

## For developers

- `ContentExportBuilder` — pure column map + row builder for nodes;
  `sanitizeCell()` neutralises CSV formula injection (values starting with
  `=`, `+`, `-`, `@`, tab, carriage return or newline, including after leading
  spaces, are prefixed with a quote). Unit tested. The resource and profile CSV
  imports in `ys_migrate` remove that quote again so an export can be imported
  back (`CsvValidatorService::removeFormulaGuard()`); change the two together. It takes no injected services, so a `DateFormatterInterface` is
  passed into `getRow()` rather than resolved inside it; event dates reuse the
  platform's existing `event_date_only` / `event_time_only` date formats. The
  post and resource publish date is a date-only field already stored as
  `Y-m-d`, so it is emitted verbatim — reformatting it would only risk a timezone
  shift of a day. **Updated** reads whichever field the matching Manage view
  renders: the current revision's `revision_timestamp` on four types, but
  `changed` on Profiles (`BUNDLE_UPDATED`). The two differ when a node is saved
  without a new revision. **Last Updated By** is `getRevisionUser()`, which is `NULL`
  when the revision's account has been deleted.
- `PeopleExportBuilder` — the same shape for user accounts: a pure column map
  and row builder, service-free and unit tested, reusing
  `ContentExportBuilder::sanitizeCell()` rather than restating what makes a
  cell safe. The two timestamp columns use a `custom` `Y-m-d` format so the
  formatter does not load a date format config entity per row, and a falsy
  timestamp yields an empty cell. Roles are read off the `roles` field
  (`referencedEntities()`) rather than `UserInterface::getRoles()`, which gets
  role labels instead of machine names and keeps the implicit "authenticated"
  role out of the cell — matching what the People screen lists.
- `Controller\ExportControllerBase` — the shared half of both exports: it
  resolves an admin view's filtered entity ids (replaying the request's
  exposed-filter query, de-duplicated because a multi-value join can repeat an
  entity; when the exposed form rejects a value, Views stops the build without a
  query, so it returns no ids and drops the form errors the download would
  otherwise leave queued for the admin's next page) and streams them to a CSV download in `CHUNK_SIZE` batches, loading
  and releasing each chunk so memory stays bounded on a long list. Each row is
  built inside a `\Throwable` catch (failure becomes a placeholder row plus a
  watchdog entry), entities failing `access('view')` are skipped and logged in
  one aggregated notice, a chunk that fails to load is logged and counted as
  failed, and a trailing summary row is written last so a truncated stream is
  detectable. Subclasses
  supply only the view, entity type, headers, row callback, and filename.
- `Controller\ContentExportController::export($bundle, $request)` — the Manage
  views, gated by the `yalesites manage settings` permission (same as those
  views).
- `Controller\PeopleExportController::export($request)` — the
  `user_admin_people` view, gated by the dedicated `export people to csv`
  permission, granted only to the Site and Platform administrator roles.
- `Plugin\Menu\LocalAction\ContentExportLocalAction` — shared by every export
  button; forwards the admin page's active filter query onto the export link so
  the button exports what you see.
- One route + one menu local action per list: five content types on their
  `view.manage_*.page_1` routes, and People on `entity.user.collection` (the
  route the People view is served from).

### Scope notes

- CSV only (opens in Excel); a native `.xlsx` format was not added. The People
  request asked for "CSV/Excel" and this is the CSV half of that.
- Considered the `views_data_export` contrib module; a single custom exporter
  was chosen to avoid five duplicated export-display configs and a new
  serialization surface. See the PR for the trade-off.
- Two headers deliberately differ from the People screen, because the screen's
  wording does not describe what the exported cell holds: "Username" is headed
  **NetID**, and "Member for" (a duration) is headed **Member since** (a date).
  The other four match the screen exactly. The KB page should call the mapping
  out so admins reading both can line the columns up.
- The user-guide/KB page lives in Yale's KB, not this repo, so extending it to
  cover People is tracked separately; this README is the in-repo reference.
