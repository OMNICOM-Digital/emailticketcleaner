# Changelog

Release history of Email Ticket Cleaner. Releases are published under [Releases](https://github.com/OMNICOM-Digital/emailticketcleaner/releases), free for everyone.

## Support period and release convention

- **Support period:** every release receives security fixes for five years from its own release date, as shown on [Releases](https://github.com/OMNICOM-Digital/emailticketcleaner/releases). A security patch does not restart the period of the release it fixes. See [SECURITY.md](SECURITY.md).
- **Feature releases** (`1.x.0`): new features, other fixes, or newly supported GLPI versions (GLPI 12 is planned for a later 1.x.0 release).
- **Security patches** (`1.x.y`, y > 0): security fixes only, never mixed with features or other changes; each is published as a GitHub Release with a Security Advisory.
- **Tags** are the plain version number without a prefix (for example `1.0.0`), matching the version in `setup.php`. Release packages are named `emailticketcleaner-X_Y_Z.zip` (for example `emailticketcleaner-1_0_0.zip`).
- Entries prefixed **Security:** fix a vulnerability or close a security gap.

## 1.1.0 — 2026-12-11

For GLPI 11.0.11 to 11.0.x, PHP 8.2 or later. No database or permission changes.

- Quoted thread removal switched off now keeps the thread: the signature and sign-off cuts stop where the next
  quoted message starts and are made in each message, so the quoted messages stay. Before, a reply with a
  signature lost its quoted messages anyway, because the signature cut ran to the end of the email (in an
  Outlook reply the quoted message sits below the sender's signature). With quoted thread removal on (the
  default) cleaning is unchanged.
- Quoted Outlook messages: Outlook renames ids in received mail (`x_Signature`, `x_divRplyFwdMsg`, one `x_` per
  quoting level). New default markers `[id^=x_][id*=_Signature]`, `[id^=x_][id*=_appendonsend]` and
  `[id^=x_][id*=_divRplyFwdMsg]` remove the quoted messages' signatures and recognise where each older quoted
  message starts. A quoted `x_Signature` block is cut like Outlook's own signature block, so text typed inside it
  stays.
- With quoted thread removal off, a quoted message is also recognised without a marker: a `<blockquote>` and the
  "On ..., ... wrote:" line right above it (a client that receives a quote can drop its marker; Outlook removes
  Gmail's `gmail_quote` class), a `<hr>`, a separator line of dashes or underscores ("-----Original
  Message-----"), and a header line starting with "From:", "Fra:", "Von:", "De:", "Od:" and the like (classic
  Outlook). These boundaries only stop a cut, so a wrong match keeps more text, never less.
- Plain-text emails with quoted thread removal off: the sign-off cut stops at the next quoted message too ("> "
  lines, separator lines, header lines, "On ..., ... wrote:"), so the thread is kept.
- New default sign-off phrases in French, Spanish, Italian, Dutch, Portuguese, Polish, Hungarian, Croatian,
  Bosnian, Serbian (Latin and Cyrillic) and Slovenian, more Czech and Slovak ones, and those languages' "Sent from
  my iPhone" footers. Two-letter abbreviations are left out; add them to the list if you need them.
- Updating adds the markers and phrases that are new in 1.1.0 to the saved lists (settings defaults version 2).
  Entries an administrator removed earlier are not added back, and switches and other settings are not changed.
- Emails with more than 500 signature markers or quoted-message boundaries get no thread cuts while quoted thread removal is off;
  they are imported as they are, with formatting stripped.
- Upgrade: replace the plugin folder (or update from the Marketplace), then run **Update** in Setup > Plugins.

## 1.0.0 — 2026-11-27

First release. For GLPI 11.0.11 to 11.0.x, PHP 8.2 or later.

- Cleans emails imported by the mail collector, for new tickets and follow-ups; items created in GLPI, through the API or forms, and later edits are never changed
- Signature removal: the signature and everything below it, recognised by mail-client markers (Outlook web, new and mobile, Gmail, Apple Mail, Thunderbird, Edison)
- Outlook's signature block is cut where the signature text starts, not as a whole: screenshots pasted into the block above the signature are kept, and text typed into it is kept when an empty line or a signature card follows
- Quoted reply and forward threads removed
- Blocks removed on their own, such as the Microsoft 365 "You don't often get email from..." banner
- Sign-off phrases: cut from a closing phrase on its own line; editable list with English, Norwegian, Slovak and Czech defaults and mail-app footers
- Regex rules on the message text or the ticket title, remove-only, validated on save
- Formatting strip: keeps text, links, lists, tables and pasted screenshots; removes styles, fonts, colours, remote images and scripts
- Inline images from removed parts are not saved as documents; real attachments are kept
- Fail-safe: on any error, or when too little text would remain, the original email is kept unchanged
- Settings in GLPI's core configuration; own right `plugin_emailticketcleaner_config`, granted on install to profiles with the General setup right
- GLPI 12 code paths are included and tested offline; GLPI 12 is declared after live tests (planned 1.1.0)
