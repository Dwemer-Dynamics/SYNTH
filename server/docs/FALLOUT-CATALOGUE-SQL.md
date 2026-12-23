# Fallout 4 catalogue SQL release

The PHP catalog sync loads the reviewed JSON as a registered catalog pack
(`bin/catalog-sync.php`, [CatalogSync](../managers/CatalogSync/README.md)). Bootstrap
runs it on every install, update and restore and imports changed packs, so
biography repairs reach existing installations without a manual reinstall. The
generated SQL is a separate artifact. Rebuild it with `python tools/build-fallout-content-sql.py` and
verify with `--check` after editing the pack and matching CSV.

`data/fallout4_catalogue_sql_manifest.json` records the SQL checksum, six
source checksums including the character attribution records, catalog identity
and counts. The release contains 300 character templates,
303 stable actor mappings, 201 equipment descriptions and 1014 lore articles
(600 topic articles and 414 NPC person articles).
Apply the database migrations before importing reference-only mappings.

## Existing data

Character templates, actor mappings and equipment descriptions use conflict
preservation. Existing standard edits and custom overlays keep precedence.
The PHP catalog sync replaces stock rows outright, because operator edits live
in the custom tables. The generated SQL is more conservative: it refreshes nine
biographies only when the entire prior factory row matches. The pack records only changed values in
`previous_factory_fields`. The other authored fields must still match and the
five optional columns must remain NULL. A deliberate empty string blocks the
repair. No custom template or encountered profile is rewritten by this step.

The generated SQL also corrects six Vault 118 factory templates. The old exclusive
`prewar` tag is removed only when all nine authored fields still exactly match
the known earlier factory row. Changes to tags, core text or any other authored
field prevent that repair; custom templates and encountered profiles are untouched.
Eighteen stock appearance refinements use the same all-nine-field match against
known earlier factory rows and update only appearance. Operator changes stop
these repairs. Reference-only bindings and additional physical-form aliases retain their
plugin-local identities. The migration never matches actors by name alone,
fills existing NPC profiles, changes voices or relationships, or merges
save-owned memories and histories.

Lore writes are scoped to the shipped factory catalogue version. Older
catalogue versions and every custom article remain intact. The shipped
version becomes active when no catalogue is active or the currently active
catalogue belongs to the same factory catalogue. An active catalogue with a
different catalogue ID remains selected. Effective custom articles retain
the application's existing precedence and access rules.

The release does not run the older broad factory cleanup or a general NPC
knowledge-tag reprojection. Existing historical migrations still precede this migration;
the new release does not replace their version records. Repeated application
does not overwrite character/item conflicts or churn unchanged lore rows.

## Equipment content

The description catalogue adds 118 fixed WEAP/ARMO identities, bringing its total
to 201. Only authored physical descriptions are seeded into `synth.descriptions`.
Special properties, origin, find locations and quest notes remain review-only.
The separate `fallout4_rare_equipment_review.json` and its 14-column review CSV
contain 43 named variants alongside fixed equipment. LVLI constructors are never
seeded as weapon/armor bases. A name or shared carrier identity cannot establish
the current instance's legendary mods.

The `fallout4-items-named` catalog pack (`fallout4_items_named.json`) ships those
43 variants. Each row is keyed by its LVLI constructor, so it never matches an
inventory base, and lists its `display_name` and carrier bases. The equipment
prompt adds a variant's text beside the base description only when an equipped
item's display name (ignoring case) and base record both match. The base row,
stock or yours, is never replaced. A legendary effect comes only from the item's
own fitted mods (`context.item_effects.v1`), never from the variant row.

Use the four-column common descriptions CSV for the existing descriptions uploader.
This selected catalogue is not a complete equipment census. Unresolved/cut records
are withheld. Proposed possession/familiarity recognition controls remain separate
development work; this release installs catalogue data and its identity mappings.
It does not add prompt, action, inventory or history projections.

## Transactions and verification

Run `php bin/catalog-sync.php verify` from the server directory to validate
every registered pack (content pack, world knowledge catalog and access tags)
without connecting to the database. `import` loads each changed pack on an idle
PostgreSQL connection, in its own transaction with its checksum record. On
failure it rolls back that pack. If commit acknowledgement is lost, run
`status` before retrying.

Check the separate generated SQL and its manifest with
`python tools/build-fallout-content-sql.py --check`. That check compares
files only and does not install data.

This follows the inherited versioned SQL seed convention while retaining
SYNTH's additive ownership rules. Keep the root MIT notice and the authored
content attribution/license files with the release.
