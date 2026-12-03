# Commerce Customer Part Number

Business buyers order by their own part numbers. A distributor's customer
knows the hinge as `ACME-H-4471`, not as your SKU `HNG-100-BLK`. This module
stores each customer's own part numbers for your product variations and uses
them everywhere the customer meets your catalog:

- **Shown** on product pages, in the cart and checkout summary, on order
  pages (customer and staff) and in the order receipt email.
- **Frozen** on each order line when the order is placed, so history never
  changes when the mapping does.
- **Searchable**: a search results area shows the product behind a part
  number typed into your search box, with an add to cart button.
- **Orderable**: a quick order page takes pasted "part number, quantity"
  lines (straight from a spreadsheet), and a block adds one by part number
  with autocomplete.
- **Managed** by staff for any customer, and by customers for themselves,
  including CSV import (in batches, with a validation report) and export.

Isolation is the point. A customer can never see, search, guess or order
with another customer's part numbers, through any page, autocomplete, View,
search index or API. (A View on which an administrator ticks "Disable SQL
rewriting" skips every access filter, this one included; see
*Troubleshooting*.) On Commerce 4, part numbers belong to the organization
a user buys for, so a whole company shares one set.


## Table of contents

- Requirements
- Installation
- Configuration
- Usage
- API
- Architecture
- Troubleshooting
- FAQ
- Maintainers


## Requirements

- Drupal 11.3 or later, or Drupal 12; PHP 8.3 or later.
- [Commerce](https://www.drupal.org/project/commerce) 3.3 or later, or
  Commerce 4, with Cart, Order, Product and Store.
- [Entity API](https://www.drupal.org/project/entity) (already required by
  Commerce).

Optional:

- [Search API](https://www.drupal.org/project/search_api), with any
  backend (database, Solr, Elasticsearch, OpenSearch): nothing extra is
  needed, but this module then also stops part numbers being indexed.
- PHP's intl extension, only if you switch on full Unicode matching (see
  Matching).
- A [private file system](https://www.drupal.org/docs/8/core/modules/file/overview#content-accessing-private-files)
  if the site runs on more than one web server (see Troubleshooting).


## Installation

Install as you would normally install a contributed Drupal module, for
example with `composer require drupal/commerce_customer_part_number` and
`drush en commerce_customer_part_number`. See
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).


## Configuration

1. **Permissions** (People > Permissions):
   - *View own customer part numbers*: give it to your business customers'
     role. They see their part numbers, search and order with them, and
     export them.
   - *Manage own customer part numbers*: also lets them add, edit, delete
     and import their own.
   - *Administer customer part numbers*: staff; every customer's part
     numbers, import, export and settings. Restricted.
2. **Settings** (Commerce > Configuration > Customer part numbers): how
   part numbers are matched (see Matching below), the label customers see
   ("Your part number", translatable with Configuration Translation), which
   order item tables get a part number column, whether the receipt email
   shows them, and limits for quick order and CSV import. Nothing needs
   setting for the basic case.
3. **Product pages**: the *Customer part number* component of product
   variation displays is shown by default. Move or hide it under Commerce >
   Configuration > Product variation types > Manage display. It never shows
   in the Cart and Summary view modes: rows there show the order's own part
   number column instead, which is the order owner's rather than the
   viewer's.
4. **Search** (optional): add the *Customer part number match* area to the
   header of your search View and set its keywords parameter (usually
   `keys` or `search_api_fulltext`).
5. **Quick order** (optional): place the *Order by part number* block, or
   link to `/part-numbers/quick-order`.

The status report says which roles can see part numbers and warns about
anything misconfigured.


## Usage

**Staff** manage part numbers at Commerce > Customer part numbers: filter by
part number, SKU or customer; add one (pick the customer and the product);
import or export CSV.

**Customers** manage theirs from the *Part numbers* tab of their account,
or straight from a product page ("Add your part number", "Change"), order
at *Order by part number*, and search with them.

**CSV format.** The first row names the columns; headings are not case
sensitive and the order does not matter.

- `part_number` (required): the customer's part number.
- `sku` (required): your product variation's SKU.
- `description` (optional): the customer's own description. An empty cell
  clears it; leaving the column out keeps existing descriptions.
- `customer` (staff imports only): the user ID, email or username (chosen
  on the form), unless one customer is chosen for the whole file.
- `customer_type` (optional): the owner entity type, `user` by default (an
  organization type on Commerce 4).

Comma, semicolon, tab or vertical bar separated; the separator is detected
from the first row unless chosen. Any character encoding: UTF-8 (with or
without a byte order mark) and UTF-16 (Excel's "Unicode text") are
recognized by themselves; for other files choose the encoding on the form or
with `--encoding` (Windows-1252, ISO-8859-x, Windows-125x, KOI8, Shift_JIS,
EUC-JP, GB18030, Big5, CP949 and every other encoding PHP's mbstring or
iconv can read). Files are converted to UTF-8 by streaming. Headings in
other languages can be mapped with the `IMPORT_HEADER` event. Existing part
numbers are updated or left alone, as chosen; "Only check the file" reports
every problem and saves nothing, so a row cannot rely on an earlier row of the
same file having been saved: if one row moves part number A from product X to
product Y and a later row gives product X the part number B, the check reports
the later row as a conflict although the real import accepts both. The report
lists each bad row with its row number and can be downloaded. An export has the
same columns and imports back unchanged. Cells that a spreadsheet would run as a
formula (starting with `=`, `+`, `-`, `@`, a tab or a carriage return) are
exported with a leading apostrophe, which the import removes again.

**Matching.** Part numbers may contain any character of any script. By
default they match ignoring case, leading and trailing whitespace, the kind
and number of spaces inside, and full-width against normal forms of Latin
letters, digits and punctuation: ` ab-100`, `AB-100` and `ＡＢ－１００` are one
part; `AB 100` is another. Punctuation counts by default: `AB-100` and
`AB100` are different parts. All of this is configurable in the settings:
make case significant, ignore spaces, or list characters to ignore (`-./`
makes `AB-100`, `AB.100` and `AB100` one part). A setting can also treat
every Unicode variant of a character as the same (NFKC, which needs PHP's
intl extension: accents typed as one or two characters, ligatures, `AB²` and
`AB2`, `Ⅷ` and `VIII`); it is off by default because it merges numbers a
buyer may mean as different. Ignoring case upper-cases with full Unicode case
mapping, so `Straße` and `STRASSE` are one part; make case significant to
keep them apart. Invisible characters that copying adds (byte order
mark, zero-width space, soft hyphen, bidirectional marks) are always
removed; joiners that Persian, Indic and emoji text need are kept. Changing
the rules updates every stored part number in a batch (or by cron or
`drush ccpn-rebuild-keys` after a config import); two part numbers of one
customer that become the same are listed in the status report until one is
changed, and meanwhile neither of the two orders anything, since either
answer could be the wrong product. Per customer, a part number names one
product variation, and a variation has at most one part number.

**Quick order quantities** may use a decimal comma after a semicolon or tab
(`AB-100; 2,5`) and digits of any script (`٣`, `３`). A quantity such as
`1,000` or `1.000` is refused rather than guessed, since it reads as a
thousand in some languages and as one in others. Where the product page's
add to cart form shows the quantity (Commerce's quantity widget on the order
item type's "Add to cart" form display), its step applies too: with a step
of 1 only whole numbers from 1 are accepted, with 0.5 only 0.5, 1, 1.5 and
so on. Part numbers may contain
commas and semicolons, so a line such as `R1,5` that is one of the
customer's part numbers but also reads as part number `R1` with quantity 5
is refused rather than guessed; `R1,5; 1` settles it.

**Decoupled front ends** get the signed-in customer's own part numbers as
JSON from `/part-numbers/data?variation[]=12&variation[]=13` (part numbers
for variations) and `?part_number[]=AB-100` (the variation behind a part
number), with the session cookie or an authentication module that applies
to every route (such as Simple OAuth). Responses are
never cached outside the browser. Placed orders carry the part number in
the order item's `customer_part_number` field, which JSON:API exposes with
the order item where the site exposes order items.

**Drush.**

```
drush ccpn-import parts.csv --customer-identifier=mail
drush ccpn-import parts.csv --customer=buyer@example.test \
  --customer-identifier=mail --mode=create --dry-run
drush ccpn-export parts.csv --customer-identifier=mail
drush ccpn-lookup buyer@example.test AB-100 --customer-identifier=mail
```

The full names are `commerce-customer-part-number:import`, `:export`,
`:lookup` and `:rebuild-keys`. Import exits non-zero when any row failed,
so a nightly ERP sync notices. Import takes `--delimiter` (auto, comma,
semicolon, tab, pipe) and `--encoding` (auto or an encoding name).


## API

Developer documentation, with examples, is in
`commerce_customer_part_number.api.php`. In short:

- **Owner resolvers**: services tagged
  `commerce_customer_part_number.owner_resolver` decide whose part numbers
  apply to an account or an order. Add one to use your own notion of a
  customer account.
- **Lookup**: `PartNumberLookupInterface` finds an owner's part numbers by
  number, by variation (batched) and by prefix.
- **Matching**: `PartNumberNormalizerInterface` turns a typed part number
  into its key; swap the service for rules the settings cannot express.
  `KeyRebuilderInterface` keeps stored keys in step when the rules (its
  fingerprint) change.
- **Importer and exporter**: `PartNumberImporterInterface` and
  `PartNumberExporterInterface` work in resumable chunks for batches, Drush
  and ERP sync code.
- **Events**: `ORDER_ITEM_PART_NUMBER` (change what an order line stores),
  `IMPORT_HEADER` (map an ERP file's headings) and `IMPORT_ROW` (rewrite or
  reject a row).
- **Cache context** `commerce_customer_part_number_owner` and the per-owner
  list tag `CustomerPartNumber::ownerCacheTag()`.
- **Views**: the order item field *Customer part number*; on product
  variations, a *Customer part number (current customer)* field and filter;
  the *Customer part number match* area.


## Architecture

**Owner.** A part number belongs to an owner, stored as an entity type and
an integer ID (`owner_type`, `owner_id`) rather than a user reference. One
storage model serves users (Commerce 3) and organizations (Commerce 4), and
sites can plug in their own customer entity. A chain of owner resolvers
answers "whose part numbers apply" for the current user, any account, and
an order. The Commerce 4 resolver calls Commerce 4's services
(`commerce_store.current_organization`, `commerce.chain_organization_resolver`,
`commerce.organization_entity_type_repository`) and reads the order's
`organization_id`; it injects them as optional services and calls them
duck-typed, because their interfaces do not exist on Commerce 3. Integer IDs
let owners be joined against user and organization tables on every database.

**Storage.** The `commerce_customer_part_number` content entity holds the
owner, the variation, the part number as the customer writes it, a
normalized key (per the matching rules; in a binary column, so database
collations never merge two keys) and a description. Two unique database
keys, (owner, key) and (owner, variation), make the mapping one-to-one per
owner even when two imports race; a validation constraint gives the readable
message first. The entity is marked internal (no JSON:API or REST resource)
and is not fieldable through the UI.

**Isolation.** Every path to a part number is scoped to the owner the
viewer shops as:

- Entity access and an entity query access handler (via the Entity API
  module) apply the same owner rule, so access-checked entity queries and
  any View built on part numbers only return the viewer's own.
- Views data never relates another table into part numbers (the owner
  filter only applies on the base table), and core's EntityViewsData is
  used deliberately instead of Entity API's, which would add a reverse
  relationship from variations.
- With Search API installed, the part number datasource is removed, and
  Search API's reverse references processor is replaced by a subclass that
  drops part numbers, so no shared index can hold them.
- Lookups take the owner explicitly; the forms, autocomplete, quick order
  and search area resolve it from the current user first. Error messages
  only ever describe the same owner's data, so they cannot be used to probe
  another customer's numbers. Hidden products read as unknown SKUs to
  customers.

**Caching.** Product pages stay shared in the render and page caches: the
part number is a placeholder (`#lazy_builder`, `#create_placeholder`) whose
output varies by the `commerce_customer_part_number_owner` cache context and
carries a per-owner list tag, so an edit invalidates only that customer's
fragments. The component is skipped in the cart and summary view modes,
where Commerce renders variations inside carts and orders: there the right
number is the order owner's, which the order item column shows. The owner
context is not a child of `user`: on Commerce 4 one user can switch
organizations, and members of one organization share entries.
Anonymous visitors own nothing, so nothing customer-specific can reach the
anonymous page cache. Views handlers declare the owner context and the
entity list tag, which Views output caching needs.

**Orders.** A base field `customer_part_number` on order items holds the
text. An order processor sets it from the order owner's mappings on every
cart refresh; a `commerce_order.place.pre_transition` subscriber writes the
final value before the receipt is sent. Placed orders are never refreshed,
so the value is frozen. The owner comes from the order (its organization or
customer), never from the current user, so staff editing a cart store the
customer's numbers. The cart, checkout and order item tables get the column
by a `hook_views_pre_view` that adds the field at run time; Commerce's views
are never rewritten, and the column disappears when no line has a part
number. The receipt uses a template suggestion that extends Commerce's and
replaces only its order items block, and only while the active theme does
not override the receipt itself.

**Matching rules and keys.** The key of each part number is stored so
lookups are one indexed equality on every database. The normalizer's rules
fingerprint is kept in state; when it changes (settings form, config import,
a swapped normalizer, the intl extension installed or removed), every key
is recomputed in place: by a batch from the settings form, otherwise by cron
(20 seconds per run) or Drush, under a lock. A key that would collide with
another of the same owner is retried at the end and otherwise left as it
was and reported, never silently merged.

**Quick order.** Pasted lines are parsed (a tab wins over a semicolon, and a
semicolon over a comma; never spaces, which occur in part numbers), then
each is checked like Commerce's add to cart form: owner, variation access
and status, store, the quantity step of the "Add to cart" form display when
it shows the quantity (read from the display's configuration; no form is
built), and the order item's own constraints including availability. A
line split at a comma or semicolon whose whole text is another of the
customer's part numbers is refused as ambiguous. All or nothing: if any line
is wrong, nothing is added and every problem is listed with its line number.

**Languages and locales.** Every string goes through `t()`; the customer
label is translatable configuration. Part numbers and descriptions are
wrapped in `<bdi>` (`dir="auto"` in the receipt email), so a part number
written left to right keeps its order on a right-to-left page. Nothing
depends on a currency, a locale, a date format or a time zone; report times
use the site's date formatter in the user's time zone.

**Databases and hosts.** Only the database API is used, with LIKE operators
mapped by each driver; the tests run on SQLite and MariaDB, and the
drupal.org CI configuration adds MySQL and PostgreSQL. Import and export
files live in the private file system, or the temporary directory when there
is none, so a read-only code base is fine. No environment variable, path or
service outside Drupal is required.

**CSV.** Reading and writing work by byte offset in chunks, so batches, Drush
and sync code handle large files with flat memory. An import first counts the
rows and refuses an oversized file before writing anything. Duplicates within a
file are caught with 128-bit hashes kept in a table of the module's own while
the import runs (a batch that carried them in its state would read and write the
whole set on every request); cron removes the rows of an import that never
finished. Uploads and exports live in the private file system when there is one,
under random names; a download is tied to the user's private tempstore, works
once, and the file is deleted after sending. Cron removes abandoned files after
a day.

**Cleanup.** Deleting a variation or an owner deletes its part numbers: up
to 100 at once, the rest through a queue on cron.


## Troubleshooting

- **Customers see no part numbers.** Check the status report: some role
  needs *View own customer part numbers*. Check that the *Customer part
  number* component is enabled on the product variation display used by
  the product page.
- **The receipt email has no part numbers.** Your theme overrides
  `commerce-order-receipt.html.twig`. Print
  `{{ customer_part_numbers[order_item.id] }}` (and
  `customer_part_number_label`) in your template's order items loop.
- **An import on a multi-server host fails with "The file could not be
  read".** Each batch request may land on another server. Configure a
  private file system, which is shared.
- **A View built on part numbers shows everything to everyone.** Its query
  settings have "Disable SQL rewriting" on, which also disables the owner
  filter. Turn it off.
- **A part number is not found after the matching settings changed.** The
  status report says whether keys are still being updated (cron finishes
  it; `drush ccpn-rebuild-keys` does it at once) or whether it now matches
  another part number of the same customer: change or delete one of the
  two.
- **An import says the file is not UTF-8.** Choose the file's character
  encoding on the import form. Excel's "CSV (Comma delimited)" on Windows
  writes the computer's legacy code page, Windows-1252 in Western Europe and
  the Americas.
- **The status report warns about Search API's reverse references.**
  Another module replaced that processor. Do not add the "Customer part
  numbers using Product variation" property to any index.


## FAQ

**Can a customer have two part numbers for one product?** No. Per customer,
a part number names one variation and a variation has one part number, so
lookups in both directions are unambiguous. The import reports the second.

**Are other customers' part numbers ever shown to staff?** Yes: users with
*Administer customer part numbers* see and edit everyone's. Order pages show
the part numbers frozen on that order to whoever may view the order.

**Does it work with Commerce 4 and Commerce B2B organizations?** It is built
for them: the organization a user buys for owns the part numbers (its
current organization, honoring an organization switch), and orders placed
for an organization snapshot the organization's. The module calls Commerce
4's organization services (`commerce_store.current_organization`,
`commerce.chain_organization_resolver`,
`commerce.organization_entity_type_repository`) and reads the order's
`organization_id` field, all checked against the Commerce 4.x branch; on
Commerce 3 those are absent and users own their part numbers. This module's
tests run the organization path against Commerce 4's own services where
Commerce 4 is installed.

**Can an ERP push part numbers over HTTP?** Not out of the box: an HTTP API
would need its own authentication and scoping. Use the Drush command, or
call the importer service from your own endpoint.

**What about invoices?** The part number is on the order item. Modules that
copy order items into invoice items need to copy the `customer_part_number`
field too.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
