# Talk Awareness

Talk Awareness tells a companion where they last spoke with the player when a location was recorded.
If the companion has no recorded conversation, the extension can flag the first meeting instead.

## Change the first meeting prompt

1. Open **Settings → Extensions** and expand **Settings** under **Talk Awareness**.
2. Set **Say when this is the first talk**. The default is on.
3. Choose **Save settings**. To remove an override, choose **Reset to default** and then **Save settings**.

You can save this preference while the extension is disabled. Use **Enable** separately to run it.
Turning off the first meeting prompt leaves reminders about previous conversations available.

## Stored data

- **Preferences** live in `conf/extensions.json` alongside the enabled extension list.
  The override key is `settings.talk-awareness.mention_first_meeting`.
- **Conversations** use the extension store key `talks`. The extension keeps the last location and game
  time in ticks for up to 500 character keys. The server normally uses `core_extension_store`.
  On first use, the database store imports legacy `data/extensions/talk-awareness.json` entries.
  Existing database values win. Alternate server roots and hosts that cannot open the database store
  use the file store.

The `dialogue.context.sections` filter adds the prompt section. The `dialogue.reply.completed` event
records the conversation. See the [extension guide](../../managers/ExtensionManager/README.md) for hook delivery.

## Command line

```text
php bin/extensions.php enable talk-awareness
php bin/extensions.php disable talk-awareness
```
