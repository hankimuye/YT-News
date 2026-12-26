# Alpha 124 · Articles and templates inside YOOtheme

Install over Alpha 123 on an isolated test site. Keep delivery disabled. YT Forms needs no update. Use a disposable newsletter with an introduction and a footer in separate sections.

## Insert an article between two sections

1. Open a private draft from **YT News → Newsletters**. In the builder, edit the **section** containing the introduction. Look for **Insert an article** (*Artikel invoegen*).
2. Pick a recent post or enter part of an older title and choose **Search**. Search returns up to 30 matches, newest first. The post ID distinguishes repeated titles.
3. Choose whether to show the featured image, publication date, excerpt and Read more button. The linked headline is always included.
4. Choose **Insert below this section** (*Onder deze sectie invoegen*). Check that the story sits before the footer. For another story below this one, edit the newly inserted section. Move sections in the builder to reorder them.
5. Edit the headline or excerpt. Save the draft, reopen it and compare the saved HTML and plain text previews. Changing a source post should leave the saved copy intact.

A private, protected, unpublished or vetoed article cannot be added by ID. The article must have a title and an eligible HTTPS link on this site. Membership plugins can exclude posts with the `yt_news_article_public` filter. WordPress visibility checks alone cannot detect every third-party restriction. A missing or unsuitable image leaves the headline and other selected fields in place. A builder page without a usable excerpt may show only its headline and link. The combined draft still has to pass all email layout and image checks.

## Reuse a design

Save a draft and choose **Save as template** in YT News. For a weekly issue with recent or handpicked groups, follow the [template setup guide](M05-alpha.123-newsletter-templates.md). Use a rule for a changing group. A story inserted with the section picker is fixed content when you save that design.

Open a different draft and choose **Library → My Layouts**. Choose **Insert at the top** or **Insert at the bottom** before selecting the design. **Replace layout** can discard the current sections without a prompt. Test replacement only in a disposable draft. Save the issue and check that the original template and the ordinary website library are unchanged.

This is a read-only list of newsletter designs. The native modal may still display write controls. Save, rename, copy or delete newsletter templates from **YT News → Newsletters**. The private endpoint rejects library writes. The website's own layouts and arbitrary dynamic sources are outside this integration.

The plugin resolves article groups when the builder loads the library. Reopen the builder to get a new selection. Only complete designs for the current builder version appear. To bound startup work, the library considers up to 64 article selections and returns up to 2 MiB of layout data. If a design is absent or requires review, open **YT News → Newsletters → My templates → Use template**. That flow checks the selection again when you create the draft. Existing issues never automatically refresh. Confirm that destinations remain public before approving delivery.

## Acceptance checks still open

On the licensed installation, repeat the two workflows above in English and Dutch. Check the sidebar and keyboard controls, two sections with the same headline, a post without an image, the three template insertion modes, native Save and reload, a concurrent edit and the saved email on desktop and phone. Confirm that reopening a template for a second issue can pick up a newer post without changing the first. Compare the website library before and after the exercise. No real mail is needed.

## Verification on 26 December 2026

The [isolated qualification run](https://github.com/hankimuye/YT-News/actions/runs/51923495387) passed 694 WordPress checks on WordPress 7.0, PHP 8.3.6 and MySQL 8.0.46. The counts were 318 with fresh plugins, 316 during the paired upgrade from Alpha 123 and 60 separate lifecycle checks. All 153 plugin PHP files passed syntax checks. The 1,000-recipient exercise used local recorders. No site or subscriber data was used.

The WordPress tests used a compatibility stub for YOOtheme. They exercised the signed endpoints, the section field configuration, permission and revision checks, search and insert, template filtering and rejection of writes. A draft saved through the draft service rendered the same HTML and plain text after an article was edited and another unpublished.

Separately, 27 offline browser checks used the supplied 5.0.59 Vue runtime and admin stylesheet, with simulated responses and a stand-in builder. The checks included keyboard search, post IDs, stale requests, repeated clicks, deleted sections, image handling and widths of 240, 280 and 320 pixels. Isolated exercises using the installed builder code and synthetic inputs also checked field registration, reactive insertion, and the order and independence of template copies in all three modes. These checks do not cover the full WordPress customizer session. No theme files are in the installer or public tests.

The build has 138 files. The locally verified installer and the independently assembled CI package share SHA-256 `179010c41ac0dd967e6322732d5f1857210cd09f023fbfad0c159265be34d8c8`.
