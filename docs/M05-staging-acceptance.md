# Testing YT Forms RC2 with YT News RC7

**Status on 27 December 2026** · The owner reached the confirmation result on Alpha 126. All five template assignments passed local checks with YOOtheme Pro 5.0.59. A live phone and desktop check remains open. The build sends real confirmation emails for eligible form submissions. Campaign sending remains separate.

Read the [operator guide](M06-operator-guide.md) and [RC7 results](M06-RC7.md) before testing. Reopen outstanding group delivery confirmations after the update.

## Design the confirmation result

Follow the [YOOtheme subscription page walkthrough](M05-alpha.128-subscription-pages.md) on a controlled site. Confirm that the five YT News page choices appear alongside the existing template types. Save a custom result, reload it and verify an actual subscription journey on desktop and a phone. Disable it and confirm the built-in page returns. Opening the existing 404 template should still display the ordinary error page.

## Guided setup

On a fresh installation, try the [first newsletter wizard](M05-alpha.122-first-newsletter.md). Upgraded sites can open it from the YT News dashboard. If you create a list during setup, reuse it in the editor checks.

## Feature freeze and article checks

The [Alpha 129 walkthrough](M05-alpha.129-article-review.md) records the version 1.0 freeze. Test a new handpicked article and a recent group. Check the proposed replacements, cancellation and one explicit refresh. Prepare a practice mailing and withdraw a referenced test post before approval. Verify the explanation and the absence of an approval. Keep the existing saved issue unchanged.

## Reusable templates

Follow the [weekly newsletter walkthrough](M05-alpha.123-newsletter-templates.md) and check two independent issues in YOOtheme. Keep delivery blocked.

## Private YOOtheme builder

Check the [eight additional elements](M06-operator-guide.md#design-a-newsletter) in a draft. Save, reopen and reuse it as a layout. Check both parts of the email. Look for visible captions and expanded answers, including in a narrow window.

Choose a full-size JPEG from the local Media Library. First leave both alt fields empty and check for an actionable message. Give the attachment a description and save again. Override it in the element, save and reopen. Check that the override remains in both email alternatives. Keep the draft private.

Follow the [article picker and library checks](M05-alpha.124-builder-articles.md) in a disposable draft. Verify that a section inserted between the header and footer survives saving, reopening and both email previews. Follow the [Save Layout walkthrough](M05-alpha.125-save-layout.md). Save a new design directly from **Library → My Layouts** and check that it remains independent after two quick draft saves. Manage the original in YT News.

## Check the upgrade

Keep a backup of RC6. Compare a saved draft, a linked article, the list and its consent history before and after the update. Check that **Tools → Maintenance** offers neither alpha cleanup nor a full reset. Leave the data in place. Use a separate disposable site for a fresh install.

## Start with the editor

1. On the isolated HTTPS site, check the backup and keep delivery blocked. Use **Plugins → Add New → Upload Plugin** to replace older versions in place. Check for **YT News 1.0.0-rc.7**, **YT Forms 1.1.0-rc.2** and **YOOtheme Pro 5.0.59**. Skip any version already installed.
2. Open **YT News → Mailing lists**. If you still need a test list, enter a name, choose the language, review the organization and notice, then choose **Create list**. For an older list without a notice, use **Add consent notice** (*Toestemmingstekst toevoegen*) and **Save changes**. Verify version 1 and the same list ID after editing. Check the list on a phone. The title and actions should be readable without horizontal scrolling. Check any site setup messages after saving. YT Forms requires a published contact page under **Settings → Contact** and initialized confirmations. Reopen the builder to refresh the choices.
3. In YOOtheme, open a published staging page without a password. Insert **Newsletter Subscription** via **Elements** or **Forms** (*Formulieren*). Select your test list under **YT News mailing list** (*Mailinglijst van YT News*) and save the page. Wait for **Newsletter form connected.** On an existing RC2 form, select **Choose a mailing list**, select the intended list again and save once. Check the default mappings below.

| Preset | Email position | Consent position | Initial state |
| --- | --- | --- | --- |
| Newsletter Subscription · Aanmelden voor de nieuwsbrief | 1 | 2 | Unchecked, required |
| Contact + Newsletter · Contact en nieuwsbrief | 2 | 4 | Unchecked, optional |

4. Check that a signed-out visitor sees the current consent notice, the email field and an unchecked consent box. Check on desktop and mobile, including keyboard focus. Change an unrelated paragraph and move the form section on the same page. Save and verify that the same signup form still works. The editor preview cannot submit a live request.
5. Inspect **Contact + Newsletter** separately. This combined form can send email to a contact recipient. It retains its separate review under **Settings → Newsletter forms** (*Instellingen → Nieuwsbriefformulieren*). Leave it disabled in this staging session.

## Live signup test

For an already connected standalone form, leave YT Forms RC2 and the existing page in place. Replace YT News with RC7. Installing the plugin sends nothing. Once installed, all connected forms can send confirmations to eligible people who request them.

1. Open the published page, enter an address you control, check the newsletter box and choose **Subscribe** once. If an earlier request is still waiting for review, use that same address. A valid unsent request can be used once. Already issued links are not resent automatically.
2. Check for one confirmation email. The default sender is the site title and the standard WordPress address on the site domain. A configured mailer may enforce its own sender.
3. Choose **Review subscription** in the message. Opening that page leaves the subscription pending. Check the list and notice, then choose **Confirm my subscription**. The private link expires after 48 hours.
4. In **YT News → Subscribers → All subscribers**, check that the correct list now shows **Confirmed**. No mailing needs to be created or sent. To finish testing withdrawal, use the unsubscribe link for that list and check that it is no longer eligible.

If no email arrives, check the status beside the list. **Awaiting confirmation** means the mailer accepted the message. Check the inbox, spam folder and provider log. **Delivery uncertain** means the provider may have accepted it, so avoid repeating the request. **Confirmation failed** means the attempted handoff was refused. A queued request without an attempt can indicate an unavailable delivery route or a site limit. The earlier review action remains available for recovery. Never include a private link or a confirmation code in a test report.

## Evidence against the approved integration plan

### RC7

Open Mailing Lists with a WordPress account language different from the site language. Verify that the dashboard follows the account. In an unsaved list, try each consent language. Check accented letters, the list name and the two Portuguese variants. Edit a suggestion and change the language. The wording must remain intact.

On an isolated site with a mail recorder, create a test list and check the subject, links and plain text of a confirmation against the list language. Verify that the footer and article action in a newsletter preview follow the saved draft language. Confirm that existing notices and drafts survive the upgrade. Have fluent speakers check long instructions, delivery actions and consent language before release.

### RC6

Use a private draft with the installed YOOtheme Pro theme. Check that the normal element picker, presets and Advanced tab appear. Map posts on an individual Grid item. Insert a Panel Slider, save and reopen the same draft. Check that the website header and footer stay out. In Preview email, verify that each card appears once, links work, columns stack and the sender and unsubscribe controls remain.

Save and reuse a newsletter template with a new public post. Check the original mailing stays unchanged. Test a new draft with a website-only widget and confirm that it remains editable while email preparation is blocked. Test a saved site layout as a copy. Do not edit the live website layout.

### RC5

The [RC5 report](M06-RC5.md) covers responsive previews and dynamic Grid and List selections. Reopen an RC4 draft with a wide image on a phone. Confirm the full picture, sender and footer fit without horizontal scrolling in both Desktop and Mobile. Compare these with the desktop view.

Try the [post selection example](M06-operator-guide.md#fill-a-grid-or-list-with-published-posts). Save and reopen a draft with different starting positions. Reuse the template after publishing a new matching test post on the isolated site. Verify the new issue updates, the earlier issue stays fixed and cancelling **Refresh articles** preserves the original copy. Check HTML and plain text with mail blocked.

### RC4

The [RC4 report](M06-RC4.md) records long List and Alert previews, captured email bytes, and the [isolated run](https://github.com/hankimuye/YT-News/actions/runs/52043163580). RC3 is the upgrade source. For a device check, use the same saved draft on a phone and desktop. Compare the last list entry and the final Alert line with both email alternatives. Save a private .eml using a synthetic address and compare it in a mail app before any connected test.

### RC3

See the [RC3 report](M06-RC3.md) and [isolated run](https://github.com/hankimuye/YT-News/actions/runs/52032271835) for the editor and image checks. RC2 is the upgrade source. The new controls apply to newsletter drafts and reusable newsletter layouts. Subscription pages have their own controls.

### RC2

See the [RC2 report](M06-RC2.md) for the shorter sending path and the [isolated run](https://github.com/hankimuye/YT-News/actions/runs/52030205464). Test the upgrade from RC1 without changing YT Forms. Verify the address list and delivery count before authorizing any message.

### RC1

The [isolated RC1 run](https://github.com/hankimuye/YT-News/actions/runs/51977410056) passed 449 fresh-install checks, 450 upgrade checks from Alpha 131 and 60 WordPress lifecycle checks on each of three databases. See the [RC1 test record](M06-RC1.md) for installer checksums, private YOOtheme coverage and the remaining connected tests. Earlier results below describe their original builds.

### Alpha 131

The [backup and recovery tests](M06-recovery.md) extend the earlier paired runs to the release preparation build. The [evidence ledger](M06-evidence.md) distinguishes coverage from open qualification work.

### Alpha 130

The [Alpha 130 run](https://github.com/hankimuye/YT-News/actions/runs/51974240391) passed 509 checks for a fresh install with YT Forms RC2, 504 for the upgrade from Alpha 129, and 60 separate WordPress lifecycle checks. The runner used WordPress 7.0, MySQL 8, PHP 8.3.6, a theme substitute and blocked outbound mail. All 146 installer files matched. SHA-256 `3e40567946a27d083a43a2181f7f125199d402294da293a7f944a126d4f999e6`.

The release-control tests used disposable copies with RC and stable version headers and the cleanup switch forced on. They checked admin actions, privacy links, ordinary batch controls, recovery from an existing hold and the delivery readiness report. The separate CLI checks included beta, malformed and missing version labels. Both the original and upgraded test environments preserved the intended split between alpha-only tools and ordinary rehearsal controls. No RC or stable build was published.

The 1,000-recipient test recorded 50 batches of 20 distinct handoffs each, with no duplicates. Results from Alpha 129 survived the upgrade. PHP 8.5.14 ran in a network-disabled container and parsed 132 YT News PHP files, then passed seven release-control cases, 13 article tests and 35 subscription template checks. The full WordPress suite used PHP 8.3.

Private local tests used WordPress 7.0 with SQLite, PHP 8.4.29 and YOOtheme Pro 5.0.59. The builder saved and reopened real article references and subscriber layouts. The editor JavaScript exercise used simulated responses. Offline Qt WebEngine checks covered 90 subscriber page layouts and 40 newsletter preview and article review cases across 320, 375, 402, 768 and 1320 CSS pixels. The newsletter cases used English and Dutch markup, synthetic service responses and WordPress admin styles. The Dutch catalog matched all 2,415 source messages and retained the format placeholders. Actual phone and desktop editing, connected delivery and inbox rendering remain open.

### Alpha 129

The [Alpha 129 run](https://github.com/hankimuye/YT-News/actions/runs/51970258539) passed 437 fresh paired checks, 432 checks upgrading from Alpha 128 and 60 separate lifecycle checks on WordPress 7.0, PHP 8.3 and MySQL 8. All 146 plugin files matched the installer. ZIP SHA-256 is `25a387c6a4d61b5712a1066c265655b77932876ae8772b935cb090bc8955efcc`.

The tests covered a changed permalink, a membership restriction, losing public access, an edited selection, nonce and revision checks, a rejected stale refresh and a single successful revision. A WordPress rehearsal declined approval after a post became private, accepted after publication was restored and retained the recorded approval after removal. Thirteen offline checks exercised the saved reference format, locking and compatibility with earlier copies. A separate local recorder received 1,000 unique simulated handoffs. No external delivery occurred.

Local verification used PHP 8.4.29, WordPress 7.0 with SQLite and the licensed YOOtheme Pro 5.0.59 builder. Native PHP save and reload retained the article reference. A real WordPress post passed the check while public and failed when password-protected, private or deleted. The generated email omitted the private section data. The separate offline JavaScript exercise used the real editor components and simulated HTTP responses. The public MySQL runner used a theme stub. Interactive editing on the intended site, connected delivery and email client checks remain open for release qualification.

### Alpha 128

The [Alpha 128 run](https://github.com/hankimuye/YT-News/actions/runs/51964169077) passed 35 template editor checks, 412 fresh paired checks, 407 upgrade checks from Alpha 127 and 60 core lifecycle checks on WordPress 7.0, PHP 8.3 and MySQL 8. The public runner used simulated theme services and recorded mail locally. This covered confirmation, replay, withdrawal, thirteen fallback cases and an offline simulation of 1,000 recipients. The runner verified all 146 plugin files. ZIP SHA-256 is `2788d91c01f907f55a0b07de46f0d425b6768f5a640b2b10faa6dfc6230cdc07`.

A separate private WordPress 7.0 installation used PHP 8.4.29, SQLite and YOOtheme Pro 5.0.59 with the same 146 installer files. All seven native theme checks and ten guidance and image checks passed. The native template controller saved and reopened each of the five page types with a picture, a section background and a plain layout. All fifteen signed-out renders retained the sample controls. The picture check enabled both AVIF and WebP. The authenticated preview displayed guidance for an empty, missing, duplicated, hidden or unsupported design and left valid previews clear. Signed-out requests exercised the confirmation, unsubscribe and invalid-link endpoints. Separate JavaScript checks used the actual theme editor components with simulated responses.

An offline Qt WebEngine check used the resulting markup and default theme stylesheet for 90 layout cases at 320, 375, 402, 768 and 1320 CSS pixels. It checked overflow, headings, button and input sizing. The width test blocked network resources and did not verify image downloads or site-specific styles. Actual editing in the site's browser, phone appearance and a real confirmation on this version remain owner checks. No external delivery occurred.

### Alpha 127

The [Alpha 127 run](https://github.com/hankimuye/YT-News/actions/runs/51959937067) passed 35 template editor checks, 402 fresh paired checks, 407 upgrade checks and 60 core lifecycle checks on WordPress 7.0, PHP 8.3 and MySQL 8. It exercised the five page assignments, 13 fallback cases, confirmation and withdrawal, plus a separate 1,000-recipient simulation. All 146 plugin files matched the installer. ZIP SHA-256 is `da72ceafb8423793c30a0800514db8e48c5deebccced62e67e5aff20e212bd5a`.

The runner used simulated theme services and an offline mail recorder. Local checks used the installed 5.0.59 source for the extension points and its default stylesheet for 100 sample mobile and desktop cases. Interactive editing with the full theme and real delivery on this candidate remain unverified.

### Earlier automatic signup test

The [Alpha 126 run](https://github.com/hankimuye/YT-News/actions/runs/51956704385) used WordPress 7.0, PHP 8.3, MySQL 8 and YT Forms RC2. The paired plugins passed 388 checks on a fresh install and 396 on upgrade from Alpha 125. All 60 WordPress lifecycle checks passed. The runner verified all 139 installer files. The ZIP has SHA-256 `10175b682123585dd1751cf8a320b5f770f968396c79f280eb6ecf922f32b071`.

Two simultaneous submissions produced one confirmation. Submitting an unattempted Alpha 125 request again sent one email and left the other waiting request untouched. The test read the links from the recorded email, confirmed the subscription and withdrew it. Removing the automatic delivery record’s proof excluded the confirmed address until the proof was restored. The runner also checked interrupted delivery, suppression and a separate simulated campaign of 1,000 recipients. The runner used a theme substitute and a local mail recorder. Live inbox delivery, the installed theme and the site’s mail provider still need the owner’s test.

### Earlier pairing

The [Forms RC2 run](https://github.com/hankimuye/YT-News/actions/runs/51948109834) tested the [candidate](https://github.com/hankimuye/Forms4YT/commit/2495f2eb4b5251cb53a81691d772abf9482f1540) against unchanged News Alpha 125. On WordPress 7.0 the paired suite passed 381 checks on a fresh install and 379 on the News upgrade path. The independent WordPress lifecycle suite passed 60. The tests exercised signed-out homepage rendering, a saved list choice, preserving the connection across unrelated edits, reconnecting after a field edit, changing lists and notices, invalid selections, duplicate instances and explicit revocation. A 1,000-recipient dispatch used a local recorder. No external delivery was enabled.

The runner used a minimal theme substitute. Separately, ten local scenarios exercised the YOOtheme Pro 5.0.59 JavaScript components using synthetic element definitions and simulated HTTP. A session with the complete theme and plugins on staging still needs confirmation. The 45-file Forms installer has SHA-256 `a254eeb040a1d1fc5b99fdf9d5a06e165437b39f5653e795aa2d6cb8ed1f0654`.

The [Alpha 122 run](https://github.com/hankimuye/YT-News/actions/runs/51913779066) passed all 529 WordPress checks, including the fresh setup wizard and the upgrade from Alpha 121. See [wizard verification](M05-alpha.122-first-newsletter.md#verification) for the browser checks and limitations.

The [26 December WordPress run](https://github.com/hankimuye/YT-News/actions/runs/51907887315) checked the Alpha 120 and Forms RC1 files against the reference installers. It passed 166 paired checks on a clean site, 164 after upgrading News from Alpha 119, and 60 separate News lifecycle checks. Both sites used WordPress 7.0, PHP 8.3.6, MySQL 8.0.46 and a theme compatibility stub. The [test instructions](../tests/wordpress/forms/README.md) describe the isolated setup.

The original anonymous signup survived the reviewed cleanup of 1,000 synthetic subscribers. Administrator review alone left the request pending. The approval step produced one local multipart message with matching links in Dutch HTML and plain text. Repeating approval produced no second message. Opening either link or previewing the choice made no consent change. The campaign audience counted zero eligible readers before confirmation, one after the explicit confirmation, and zero after list-only withdrawal. A reused confirmation could not restore consent. The second membership, suppressions and other records stayed intact.

Offline Chrome checked the captured code-entry and review pages, keyboard choices, removal of private URL fragments and page fit at 320, 402 and 1024 pixels. PHP's native mail function remained disabled. The run did not contact an external inbox, deliver a campaign or exercise the installed YOOtheme editor. Those staging observations remain separate.

See [Alpha 119 list setup and verification](M05-alpha.119-inline-list-notices.md) for the list workflow. The [Alpha 118 runner results](M05-alpha.118-RC1-tests.md) and [earlier WordPress run](https://github.com/hankimuye/YT-News/actions/runs/51352523455) cover the preceding pair. The earlier local follow-up checked both presets with the supplied 5.0.59 Vue runtime, extracted editor methods and PHP Builder classes. Twelve assertions passed across save and reopen, layout recognition, authorization, inert preview, signed visitor rendering and field mapping. WordPress storage and list notices were simulated in that local check. The licensed files stayed local.

The table covers all 27 primary IDs from [IP-01](IP-01-implementation-plan-v1.0.md). It distinguishes test evidence from owner acceptance. Test definitions are in [DD-04](DD-04-yt-forms-integration-v1.0.md) and [DD-07](DD-07-administration-security-operations-v1.0.md).

| Checks | Evidence | Still to observe |
| --- | --- | --- |
| F01, F23 | Stable 1.0.0 ZIP digest, preserved cached submissions, rejection of RC1 tokens by both old endpoints, downgrade and reactivation on WordPress | None for the isolated upgrade test |
| F02, F03, F22, S10 | Missing and incompatible peers, both load orders, deactivation, stale bindings and independent contact handling | None for the tested combinations |
| F04, F24 | Real Builder and Vue components locally, Dutch catalogs and Chrome focus, errors and keyboard behavior | Visual editor, reopening and published appearance on staging |
| F05, F06, F07, F08 | Standalone submission, unchecked contact, mapped second email, ordinary contact kept independent | Pending request on staging |
| F09, F10, F11, F12, F13 | Field and binding changes, invalid tokens, stale notices, duplicate instances and revoked authorization | Confirm the displayed staging list and fields |
| F14, F15 | Spam, origin, rate and upload checks plus the restricted request payload | Connected challenge providers were excluded |
| F16, F17, F18 | Concurrent MySQL sessions, replay and suppression, WordPress approval, locally captured email, anonymous confirmation and list withdrawal, audience eligibility | Delivery to one approved inbox and the consent journey on staging |
| F19, F20, F21 | Failed notification with preserved pending subscription, unavailable News with contact retained, uncertain outcomes without automatic retries | No external failure injection needed |
| F25 | Original PHP, JavaScript, CSV, upload, conditional, template and browser regressions. The accessibility fixture was corrected to use the renderer’s JSON format. | Visual confirmation on the installed theme |
| F26 | Isolated runner captured notifications, blocked delivery, recorded versions and removed the disposable database | Owner’s staging result and confirmation of cleanup |
