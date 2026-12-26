# Alpha 119 · First consent notice in Mailing lists

26 December 2026 · YT Forms 1.1.0-rc.1 remains unchanged.

## Administrator workflow

In **Mailing lists**, enter the title and optional description. Check the controller, language and notice before selecting **Create list**. The suggested text follows the title and language until edited. Review it for the intended content and frequency. The administrator can also enter the full notice without JavaScript.

For an active list without a published notice, choose **Add consent notice** and save the changes. The list keeps its ID. A list with an existing notice retains the administrative label editor. **Subscribers → Consent & Import** still provides version history, later revisions and imports. Publishing a notice never grants permission to email anyone.

List setup creates version 1 and the list in one database transaction. Repeating the same request cannot create another list. A conflicting request, stale revision or archived list cannot replace an existing notice. If the initial subscriber and notice tables are missing, a setup administrator sees an explanation before saving. Schema initialization runs separately before the transaction. Viewing the form does not initialize storage.

The save result alerts administrators when YT Forms still needs a public contact page or confirmation setup. Reopen the builder to refresh the mailing list selector. The existing requirements for HTTPS, permissions, approval of the published form, and explicit confirmation remain in effect. Previously reviewed group sends need fresh approval after an upgrade.

## Verification

WordPress 7.0, PHP 8.3.6 and MySQL 8.0.46 passed the following checks with mail blocked.

| Run | Result |
| --- | --- |
| Fresh installation with Forms RC1 | 75 passed |
| Upgrade from Alpha 118 with Forms RC1 | 73 passed |
| News lifecycle, withdrawal and upgrade | 60 passed |
| Chrome 158 on the list page | Passed on both installations at 320, 402, 768 and 1024 pixels |
| Capacity rehearsal | 1,000 distinct synthetic copies recorded in order across 50 callbacks |

The paired checks verified the Forms list choices, new and existing lists, rollback on a failed notice write, duplicate submissions, stale edits, protected versions and archiving during setup. List creation and editing left subscriber, membership and consent counts unchanged. The browser tests covered English and Dutch suggestions and preservation of custom text. A separate local layout check passed 33 simulated cases, including long text and right-to-left layouts.

- [Isolated WordPress and Chrome run](https://github.com/hankimuye/YT-News/actions/runs/51882263411)
- YT News 0.1.0-alpha.119 installer SHA-256 `1828c2f772b350018203cf2c93c95f960f735b0203c3a4ffd88ea722bf3ece80`
- YT Forms 1.1.0-rc.1 existing installer SHA-256 `46f9c62b7e5dc85c0e9ad0936bdb4373093887ef1c9dd790449e553f036eb064`

The paired runner substitutes the theme version checks and uses synthetic data. Chrome renders the WordPress list page with core and plugin styles offline. The [staging checklist](M05-staging-acceptance.md) covers the licensed builder, device display and inbox confirmation.
