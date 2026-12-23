# FactionManager

The Factions page at `/ui/configuration?tab=factions` lists the global Fallout 4 catalogue.
`FactionEditor` filters it and checks revisions for single edits and reviewed bulk visibility changes.
The edit API uses `/api/v1/edit/factions`. Clearing a field restores its inherited value.
Overrides survive world refreshes and leave vendor stock, caps and player rank alone.

## Evidence and identity

`FactionCatalog` uses the system `Faction` entity. The key is the lowercased origin plugin and
eight-digit local FormID. Only a unique Fallout4.esm mapping in slot 00 can supply world data.
Movable slots need actor evidence because the world feed has no historical plugin owner.
The editor counts distinct non-player actor identities across playthroughs.

A v2 context from the latest active Fallout load can also contribute durable faction names and
editor IDs. The validated init prefix and reported plugin must agree. Each distinct alias retains
its first source session, generation, sequence, runtime, init digest and observation mode.
These aliases participate in visibility and revision checks even after the actor changes.
They contribute no members, runtime ID, market data or vendor status. This is incremental discovery.
An absent membership does not delete a faction or certify that every loaded faction was seen.

Init claims take an exclusive transaction lock before assigning their event IDs. Actor claims take
the shared lock before reading the latest init. Only verified members reach actor and NPC metadata.
Rejected entries make a mixed list partial. An entirely rejected list preserves the previous reading.
Only an explicit complete empty list clears membership. Delayed NPC registration uses the locked
actor metadata. The original context and protocol event remain unchanged.

Effective and base-only samples accept complete or partial lists. Omitted completeness means
legacy partial data. Missing or unknown observation modes and invalid or unavailable quality
supply no memberships. Negative ranks and inconsistent stable identities are excluded.

## Prompt visibility

Names and descriptions resolve independently from faction edits, manual or imported text,
stock text and the shipped list. Plugin spelling is case-insensitive in both text sources.

Within each source, conflicting nonempty values skip that field and hide the faction by default.
An explicit visibility wins. Otherwise all eligible aliases
for a key, including the current prompt batch, share the strictest automatic decision.
Hidden excludes both views. Secret appears only in the member's own profile. Public can also
appear nearby. Other actors' labels never supply a member's prompt text.

The shipped list is `resources/factions/fallout4-curated.json` (see its README). It covers
the seven official masters: it names their real groups, gives each a short description and
a default visibility, and hides every other faction of those masters, since most of them
only steer scripts, crime, vendors or combat. An entry applies when the game reports no
editor ID or the same one; a different editor ID counts as unlisted. Factions of other plugins
keep the automatic rules. A profile
lists a repeated line, such as two records sharing a shipped name, once.

One grouped read checks stored evidence for the requested keys. A profile shows up to eight
memberships with inline descriptions. Nearby actors show up to three names each. The optional
group descriptions section includes each displayed public key once.

## Native catalogue batches

FactionExport accepts up to 200 identities from one current, acknowledged v2 init.
The caller supplies its session, generation, runtime and canonical init digest. Each record has
plugin, formid (runtime map key), local_formid (both eight uppercase hex digits), game_name
and editor_id. Empty labels carry no invented name. Replays return only the number of new aliases.
A rejected batch writes nothing. There is no membership, completion marker or deletion authority.

Migration 53 stores each alias by init digest, plugin, local FormID, game name and editor ID.
PostgreSQL enforces uniqueness across those five fields. Doctrine uses a generated row ID
to distinguish aliases with spaces in their names. The system FactionExport class sends writes
to FactionExportDao. Only the latest completed, active init can supply export evidence. A newer
pending init also excludes earlier exports.
