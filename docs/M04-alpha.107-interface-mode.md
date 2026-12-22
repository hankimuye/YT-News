# M04 · Alpha 107 · Easy and Advanced modes

23 December 2026 · WordPress plugin 0.1.0-alpha.107

## Choose a mode

Go to **YT News → Settings → Interface**, select **Easy** or **Advanced**, and choose **Save changes**. On a Dutch site, choose **Instellingen → Interface → Eenvoudig** or **Geavanceerd**, then **Wijzigingen opslaan**. The current mode beside YT News is a shortcut to this setting.

The choice is personal. A new account starts in Easy, as does an existing account after upgrading from Alpha 106. You can change your preference at any time.

| Task | Easy | Advanced |
| --- | --- | --- |
| Write or edit | Newsletters → Drafts | Newsletters → Drafts, with the saved YOOtheme Pro version |
| Prepare a copy | Preview email → Select recipients | Campaigns → New campaign or Create campaign from the draft |
| Reopen a copy | Newsletters → Saved mailings → Open mailing | Campaigns → Open campaign |
| Check delivery | Guided review, with manual checks folded away | The same guided review, with manual checks expanded |
| Send | Separate, explicit confirmation | The same confirmation and limits |

## One newsletter, two campaigns

Suppose you write **Paper Calf #1**. The newsletter is the draft you can keep editing. A campaign keeps a copy of the revision you chose, together with the delivery method. You select its recipients separately. You might prepare the first copy for an internal review, edit the draft and prepare a second copy later. Changing the draft leaves the first copy intact.

To try Advanced, open **Campaigns**. If prompted on first use, an administrator can choose **Set up campaigns**. Select a draft under **New campaign**, choose **Review newsletter** and check the version. Choose the delivery method, then **Create campaign**. This saves one copy. You can rename it and select recipients. Switch back to Easy and open **Saved mailings** to find that same copy.

Creating a campaign, changing modes and opening manual checks send no email. A test email is optional. The [guided confirmation](M04-alpha.106-review-and-send.md) still requires one explicitly selected, confirmed subscriber. Only the final confirmation can make a real newsletter delivery attempt. Each approved mailing allows one attempt. Bulk and scheduled newsletter delivery remain disabled.

## Permissions and upgrades

The preference is stored in the signed-in user’s WordPress metadata as `yt_news_interface_mode`. A missing or unrecognized value displays Easy. Opening the page does not create metadata. Saving requires an authenticated POST with a valid WordPress nonce and one allowed choice. It cannot target another account.

A writer with newsletter editing rights can see the saved YOOtheme Pro version in Advanced. Creating and viewing campaigns still requires campaign preparation rights. Users with delegated editing or preparation rights can adjust their interface without receiving the administrator’s delivery, contact or retention settings. Changing modes leaves site configuration, subscribers, mailing lists, consent, scheduling, approvals and sent records in place.

## Verification

The packaged ZIP passed 524 checks in 19 targeted groups, including fixture checks. The selection covers the interface, campaign preparation, role boundaries, an in-place upgrade from Alpha 106 and the guided delivery workflow. The separate guided upgrade fixture starts at Alpha 105. These groups are a subset of the full release suite.

The disposable installation used WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13. Chromium 156 covered English desktop and Dutch mobile navigation. Local mail recorders covered the delivery paths, including WP Mail SMTP Lite 4.11.0. No external deliveries were made. See [running the interface tests](../tests/editor/README.md#easy-and-advanced-modes).

All 106 plugin PHP files passed syntax checks. The Dutch catalog covers 2,017 messages. All 113 packaged files matched the checked sources.

| Test group | Passed |
| --- | ---: |
| `admin-tabs` | 63 |
| `campaign-test` | 31 |
| `campaign-trial` | 42 |
| `help-browser` | 49 |
| `interface-mode` | 19 |
| `interface-mode-browser` | 14 |
| `newsletter-approval-browser` | 24 |
| `newsletter-flow` | 31 |
| `newsletter-flow-browser` | 26 |
| `newsletter-guided` | 19 |
| `newsletter-guided-browser` | 10 |
| `newsletter-guided-upgrade` | 8 |
| `newsletter-readiness-browser` | 16 |
| `newsletter-single-browser` | 16 |
| `newsletter-single-routes` | 28 |
| `selection-trial` | 7 |
| `subscriber-selection` | 35 |
| `subscriber-selection-browser` | 26 |
| `wp-upgrade` | 60 |
| **Total** | **524** |

Installer SHA-256

`921a935b7e264ee6e94238c39e2885b68cbb60396ea337ab190eb7b5959094d6`
