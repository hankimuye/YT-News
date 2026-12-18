# M03 · Newsletter and campaign names

## What changes in alpha.53

In **YT News → Newsletters** or **YT News → Campaigns**, use the row reference and revision to distinguish records with the same name. Open **Rename**, edit the name and choose **Save name**. A successful save returns to that row. Campaign review also offers **Rename**. The lists stack on small screens and keep the revision and save time labelled.

The newsletter starts with its original draft title. The campaign starts with its recorded email subject and continues to show that subject separately. Both names are independent. Renaming a newsletter updates the list, preview and source chooser. An existing campaign keeps its own name. For a subject change, open the newsletter's **Preview email → Email settings**. A prepared campaign retains its original subject and content.

## Storage and permissions

An in-place replacement of alpha.52 requires no new setup step. Back up the database including WordPress options. A changed name creates a single site option keyed by kind and complete record ID. It is excluded from autoload. The value records the latest name, version, actor and UTC timestamp. Saving an unchanged name creates no entry. The list's saved date and revision still refer to the content.

- The original newsletter title remains in the protected revision history. Earlier drafts without explicit email settings still derive the initial subject from that original title.
- The campaign name is separate from the frozen HTML, text, subject, content hash, audience, approval and rehearsal queue. The short reference is for display only. The full campaign ID identifies the record for writes.
- The authenticated HTTPS POST checks the existing newsletter editing or campaign preparation permission. Its nonce binds the user, record, kind, originating view and name version. Plain names accept up to 160 characters. The server rejects empty names, markup, control characters and malformed fields.
- A unique option key protects the first save. Later writes compare the previous option bytes before updating. Reopen the page if another tab saved first. If an option fails validation, the original text remains visible with a warning and that rename form is withheld. A damaged option cannot silently replace content.

## Verification

The [disposable test suites](../tests/editor/README.md) use WordPress 7.0, PHP 8.4.28, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The historical migration fixture supplies earlier layout data only. The theme, test environment and fixture data are excluded from the plugin ZIP.

The upgrade test starts on alpha.52 with two newsletters named “My first newsletter”, multiple campaigns with the same subject and an approved queue. It renames one draft, compares its original history hashes and rendered output, exercises later layout and subject edits, and renames a campaign through both screens. It compares the underlying campaign, audience, approval and queue before and after. Additional cases cover separate capabilities, tampering, stale submissions, international text, literal punctuation and a damaged name.

The offline browser checks use rendered plugin screens with WordPress styles and isolated PHP handlers. Desktop Chromium and 390 × 844 touch WebKit each save, reload and verify one of the identically named newsletters. They also rename a campaign from both screens. These checks use a minimal administration shell and follow the verified redirect locally. They do not exercise a physical iPhone, a live login or the owner's website. The separate newsletter editor tests cover the Back boundary and desktop image selection and saving. Mobile Save Layout is unchanged.

### Results

| Checks | Passed |
|---|---:|
| Prior regression coverage, including the alpha.52 lifecycle upgrade | 2,620 |
| Rename permissions, persistence, integrity and upgrade | 68 |
| Clean WordPress installation and diagnostics | 56 + 5 |
| Editor navigation and image handling | 6 |
| Rename flows in Chromium and WebKit | 4 |
| **Total** | **2,759** |

Two editor fixtures initially expected the former table markup and record shape. The updated assertions verify revision numbers by row ID and require the original draft fields plus exactly the initial name version. Both suites passed on rerun against the same ZIP, with 83 editor and 34 migration checks included above.

PHP syntax passed on 95 files. Both public fragment form checks passed separately. The Dutch catalog passed source, placeholder and gettext checks for 1,177 keys including four plural entries.

The ZIP contains 64 plugin files and is 342,798 bytes. SHA-256 `88382db0e364fff46987c5f0f0cd44c66ad4298ddead72ce6056b8f19a5b2a1f`.

This is a staging release. Delivery remains disabled. The [remaining M03 work](M03-alpha.52-automatic-rehearsals.md#remaining-m03-work) is unchanged.
