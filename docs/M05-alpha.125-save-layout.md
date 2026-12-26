# Alpha 125 · Save a newsletter template in YOOtheme

Install over Alpha 124 on a test site with sending disabled. Keep the existing YT Forms version. This build adds a create-only action to the newsletter builder. The website builder continues to use its own layout library.

## Build a reusable weekly edition

1. Open a YT News draft in YOOtheme. Make the introduction and footer separate sections. Include only the articles that should appear in every issue.
2. Choose **Library → My Layouts → Save Layout**. In the **Save as newsletter template** dialog (*Opslaan als nieuwsbriefsjabloon*), enter a new name such as *Weekly edition*. Choose **Save template**.
3. The whole layout is copied, including edits that you have yet to save in this issue. The draft retains its own Save button. Save that separately if you want to keep these edits in the current issue.
4. In **YT News → Newsletters → My templates**, choose **Edit template** to add a changing selection. For example, place three recent posts from a category above the footer and add a handpicked article from the archives. Use [the article group settings](M05-alpha.123-newsletter-templates.md) for one or two columns, image, date, excerpt and link.
5. For a new issue, choose **Use template** to review the matches before opening a new draft. In an existing draft, you can also insert the design from **Library → My Layouts**. Choose **Insert at the top** or **Insert at the bottom** to keep existing sections. **Replace layout** may discard current sections without asking.
6. For a one-off story, edit a section and [insert an article](M05-alpha.124-builder-articles.md) below it. Edit the headline and save. Reopen the draft and check both email previews.

## What the button saves

- The newsletter template receives a new ID. Duplicate names in the builder are rejected. Manage, rename or delete existing templates in YT News. Native library uploads, renamed entries, overwrites, individual presets and deletes have no write access to the shared site library through this editor.
- The copy contains the current design and fixed articles. It excludes subscriber lists, sending approval, schedules and queue state. If you open a template with article rules and save the resulting issue as a new design, the displayed stories are copied. To keep the rules themselves, duplicate the original through **Edit template → Save as a new template**.
- If an image or layout cannot be validated, check the preview before trying again. If saving fails because another editor has changed the draft, copy your unsaved changes before reopening from YT News. The server continues to reject conflicting writes.
- The editor now uses the revision returned by an accepted draft save immediately. An earlier preview arriving late cannot restore a revision token that this editor has already superseded. Opening or reloading the draft starts with the server's revision.

## Staging check

On an isolated WordPress installation with the licensed theme active, repeat the workflow with a disposable draft. Create a template before saving the draft, then change one headline and save the draft twice in quick succession with different edits. Reopen the issue and use its template for a second issue. Check the saved headline, the two HTML and plain text versions, the article order, links and image alt text. Confirm that the site layout library is unchanged. Keep real sending blocked.

## Verification on 26 December 2026

The [final isolated run](https://github.com/hankimuye/YT-News/actions/runs/51942710773) passed 738 WordPress checks with WordPress 7.0, PHP 8.3.6 and MySQL 8.0.46. A fresh plugin pair passed 340 checks, the upgrade from Alpha 124 passed 338 and the separate WordPress lifecycle suite passed 60. The runner checked syntax for 153 PHP files and completed the 1,000-recipient simulation with local recorders.

The WordPress tests used a compatibility stub for YOOtheme. A temporary local HTTP server handled signed editor requests through PHP's input stream with real disposable WordPress session cookies and nonces. The tests created a new template, retrieved it from another session, saved the draft twice without an intervening preview and reopened the second revision. The stored layout, media, HTML and plain text matched the reviewed copy. Tests rejected malformed requests, duplicate names, replayed saves, stale sessions and native website library writes.

Separate offline tests used the supplied YOOtheme Pro 5.0.59 code with simulated HTTP responses. They exercised the native Save Layout event, dialog, library import, page serialization, delayed preview responses and visible save errors. The article picker passed 27 browser checks. The English and Dutch template dialogs each passed 15 checks in an embedded browser, including widths of 280, 320, 402 and 700 pixels. No licensed theme source went into the plugin or the public runner.

The remaining staging check combines the licensed browser session and WordPress on the same test installation. No live site was changed and no campaign was sent. The 139-file installer matched the independently built package with SHA-256 `f4045f2aaba36f07b772191a42949a5382e6c08053a255d27cebc8940ac1c41a`.
