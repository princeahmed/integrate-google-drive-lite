<?php
/**
 * Changelog shown on Dashboard > What's new.
 * Add each release at the top: date, and items under new / enhancement / fix / remove.
 * Items may start with "Fix:", "Improve:", "New:" or "Upgrade:" to set their group.
 */

defined( 'ABSPATH' ) || exit;

return [
        'v.2.1.3' => [
                'date' => '2026-12-22',
                'highlights' => [
                        'fix'      => [
                                'File Browser modules going blank',
                        ],
                ],
                'fix' => [
                        'Fix: File Browser modules could go blank on pages that load their modules more than once (for example Elementor pages).',
                        'Fix: Your last opened folder is kept when a page reloads its modules, instead of jumping back to the start folder.',
                ],
        ],
        'v.2.1.2' => [
                'date' => '2026-12-06',
                'highlights' => [
                        'improved' => [
                                'Safer Google sign-in',
                                'App folder works in every folder picker',
                        ],
                        'fix'      => [
                                'Contact Form 7 uploads',
                        ],
                ],
                'enhancement' => [
                        'Improve: Safer Google sign-in. The secret key is no longer stored inside the plugin.',
                        'Improve: App folder accounts can now pick the app folder itself in every folder picker.',
                        'Improve: Upload boxes with no folder picked save to your main Drive folder again.',
                        'Improve: A short connection problem no longer shows a Google account as disconnected.',
                        'Improve: Upload boxes show a clear message when their folder can no longer be opened.',
                        'Improve: Saved preview images load much faster and use far less server resources.',
                ],
                'fix' => [
                        'Fix: Contact Form 7 uploads failed with a “no permission” message when no upload folder was set.',
                        'Fix: The Contact Form 7 Configure button did not open on non-English sites.',
                        'Fix: WooCommerce upload boxes showed a “no permission” error after the upload folder or Google account was changed.',
                        'Fix: Preview images that could not load caused repeated server errors.',
                        'Fix: Uploads failed with a “no permission” error when “Overwrite files” was on and the user could not delete files.',
                        'Upgrade: Please update soon. Older versions will stop connecting to Google with the built-in app.',
                ],
        ],

        'v.2.1.1' => [
                'date' => '2026-12-02',
                'highlights' => [
                        'new'      => [
                                'Sizes and file counts before a backup',
                                'Large-file warning: keep or exclude',
                                'New backup emails',
                        ],
                        'improved' => [
                                'Simpler Backup settings',
                                'Faster Google Drive transfers',
                        ],
                        'fix'      => [
                                'Module Builder blank page',
                        ],
                ],
                'new' => [
                        'New: See the size and number of files in each part before you start a backup.',
                        'New: Get a warning for files over 300 MB, then keep or exclude each one.',
                        'New: Better-looking emails for backups, restores and the weekly check.',
                ],
                'enhancement' => [
                        'Improve: Simpler Backup settings with a sidebar. Schedules are now inside Settings.',
                        'Improve: Faster uploads to and downloads from Google Drive.',
                        'Improve: “Leave out” is now called “Excludes”.',
                        'Improve: If only one Google account is connected, backups use it automatically.',
                        'Improve: A running backup or restore shows its current step.',
                ],
                'fix' => [
                        'Fix: The Module Builder showed a blank page on some sites.',
                        'Fix: “Skip very large files” missed files in the site’s root folder.',
                        'Fix: Small layout issues in the Back up now window.',
                        'Upgrade: Clear your page cache after updating.',
                ],
        ],

        'v.2.1.0' => [
                'date' => '2026-11-21',
                'highlights' => [
                        'new'      => [
                                'Backup & Restore to Google Drive',
                                'Scheduled backups (PRO)',
                                'Backups to keep (PRO)',
                                'Move a site to a new host (PRO)',
                        ],
                        'improved' => [
                                'Refreshed Dashboard',
                                'New What’s new and Help tabs',
                                'Mobile-friendly pages',
                                'Clearer Data privacy tab',
                        ],
                        'fix'      => [
                                'Search returns only matching names',
                                'Client Reviews thumbnails',
                                'Clear error if Google files are missing',
                        ],
                ],
                'new' => [
                        'New: Backup & Restore (Google Drive → Backup & Restore). Back up the full site, the database or files to Google Drive, and restore with one click. Every part is checked in Google Drive after upload, and a restore can be undone for 7 days.',
                        'New: Scheduled backups (PRO): hourly to monthly, at the time you choose, in the site time zone.',
                        'New: Rules for how many backups to keep (PRO): the latest N of each schedule, or a daily, weekly and monthly set, with an optional Google Drive space limit.',
                        'New: Move a site to a new host or address (PRO): restore another site’s backup and its addresses and paths are updated.',
                        'New: Backup checks, an activity log and email notices when a backup or restore fails.',
                ],
                'enhancement' => [
                        'Improve: Dashboard redesign: new hero illustration, Overview cards, a grouped What’s new card, a slim privacy bar and centred tabs that stay in view.',
                        'Improve: What’s new tab: one release history with filters and the latest 5 versions.',
                        'Improve: Help & FAQ tab: search first, questions grouped by topic, and answers about popular features and integrations.',
                        'Improve: Admin pages and front-end modules work better on phones and tablets.',
                        'Improve: Data privacy tab: a clearer layout that shows where your files and access keys are kept, and how to disconnect.',
                        'Improve: New quick tour video in the Dashboard and Module Builder.',
                ],
                'fix' => [
                        'Fix: Search now only returns files whose name contains what was typed, and full-text search looks for the exact phrase.',
                        'Fix: Client Reviews thumbnails no longer break after a few hours, and files from a second Google account show their thumbnails.',
                        'Fix: A clear message instead of a fatal error when the Google library files are missing.',
                        'Upgrade: Clear your page cache after updating.',
                ],
                'video'   => 'https://youtu.be/SmnMbB7Ctdw',
                'article' => 'https://softlabbd.com/docs/how-to-back-up-restore-and-move-your-wordpress-site-with-google-drive/',
        ],

        'v.2.0.0' => [
                'date' => '2026-11-03',
                // Short lines for the Dashboard card. The full notes below are on Dashboard → What's new.
                'highlights' => [
                        'new'      => [
                                'Redesigned admin pages',
                                'Google Sheets table module',
                                'WooCommerce ↔ Google Sheets sync',
                                'Account setup wizard',
                                'Client Reviews inbox',
                        ],
                        'improved' => [
                                'Analytics with email reports',
                                'Faster folders and search',
                                'Watermarks on HEIC, TIFF and RAW',
                                'Tidier Google Drive menu',
                        ],
                        'fix'      => [
                                'Form uploads for logged-out visitors',
                                'Elementor Forms and MetForm uploads',
                                'PHP 8.5 deprecation notices',
                                'Account details hidden on public pages',
                                'Google Docs sizes and duplicate files',
                        ],
                ],
                'new' => [
                        'New: Redesigned admin pages: Dashboard, File Browser, Module Builder, Settings, Accounts, User Folders, Client Reviews and Analytics.',
                        'New: Google Sheets table module: tables, cards, lists or accordions with several tabs, 10 themes and automatic or live sync.',
                        'New: WooCommerce Sync with Google Sheets: two-way product sync and order sync. Turn it on in Settings → Integrations → WooCommerce.',
                        'New: Account setup wizard, folder management for Specific Folders accounts and Browse files in the account menu.',
                        'New: Client Reviews inbox with statuses, private notes, history and emails.',
                ],
                'enhancement' => [
                        'Improve: Statistics is now Analytics, with scheduled email reports and a data retention setting.',
                        'Improve: Folders open faster and search is much faster in modules with many subfolders.',
                        'Improve: Watermarks now work on HEIC, TIFF and camera RAW images.',
                        'Improve: The Google Drive menu is grouped by task, and the Settings sidebar stays in view.',
                ],
                'fix' => [
                        'Fix: Ninja Forms and Fluent Forms upload fields for visitors who aren\'t logged in.',
                        'Fix: Elementor Forms and MetForm upload fields on pages where Elementor caches widget output.',
                        'Fix: Removed curl_close() calls deprecated in PHP 8.5.',
                        'Fix: Public module pages no longer include the connected Google account\'s name, email and storage details.',
                        'Fix: The Computers section, duplicate Media Library files, and Google Docs showing a "1 Byte" size.',
                        'Upgrade: Requires WordPress 6.2 or newer. Clear your page cache after updating.',
                ],
        ],

        'v.1.6.8' => [
                'date' => '2026-10-07',
                'fix' => [
                        'Fix: Include users linked to parent Private Folders in upload notifications while preserving module permissions and account/file scope validation.',
                        'Fix: Restore historical download links through current module permissions.',
                        'Fix: Newly copied shared download links no longer expire.',
                        'Upgrade: Preserve surviving legacy download tokens in resumable batches while retaining their original expiry.',
                ],
        ],

        'v.1.6.7' => [
                'date' => '2026-10-01',
                'fix' => [
                        'Fix: Render Google Drive upload headings correctly in HTML form notification emails while safely escaping heading text.',
                        'Fix: Restore uploads for previously created File Uploader modules with legacy upload settings while preserving user permissions and folder access restrictions.',
                ],
        ],

        'v.1.6.6' => [
                'date' => '2026-09-30',
                'fix' => [
                        'Fix: Restore form submission after uploads by waiting for server verification and handling failed uploads correctly.',
                        'Fix: Resolve dynamic file and folder names using form fields, form details and entry IDs, including Formidable field IDs.',
                        'Fix: Preserve upload descriptions, special characters and final renamed file metadata in Formidable entries.',
                        'Fix: Keep uploads and form renaming on the selected Google Drive account.',
                        'Fix: Initialize WooCommerce guest upload sessions and correct uploader authorization flags.',
                        'Fix: Prevent checkout upload lists from overflowing and fix missing folder icons in product upload settings.',
                        'Improve: Generate scoped download links that anyone holding the link can use for seven days without a login or WordPress nonce.',
                        'Upgrade: Clear page caches after updating. Generate new shared download links to replace older nonce-based links.',
                ],
        ],

        'v.1.6.5' => [
                'date' => '2026-09-25',
                'fix' => [
                        'Enforced module permissions and account/folder scope for Drive operations.',
                        'Restricted upload cleanup to verified uploads and corrected Drive failure reporting.',
                        'Preserved trusted integration downloads with expiring scoped links.',
                        'Fixed PHP 7.4 string-function compatibility.',
                        'Fixed proofing management access, submission ownership and CSV email download grants.',
                        'Reduced repeated Drive metadata requests and prevented shortcut traversal loops.',
                        'Updated and locked build dependencies; no reported npm audit vulnerabilities at build time.',
                        'Upgrade: clear page caches, resave unsigned data-only shortcodes as saved modules, and update custom upload clients for upload receipts.',
                ],
        ],

        'v.1.6.4' => [
                'date' => '2026-09-22',
                'fix'  => [
                        'Fixed WooCommerce uploaded file and folder names not resolving order and customer placeholders, including guest orders.',
                        'Fixed WooCommerce order metadata placeholders with HPOS and user metadata placeholders in naming templates.',
                        'Fixed WooCommerce checkout upload handling for mixed carts and repeated checkout hooks.',
                        'Fixed custom upload folder naming templates not being passed to the uploader.',
                        'Fixed scheduled file cache clearing using an invalid callback.',
                        'Fixed lightbox control and navigation icons being overridden by theme button fonts.',
                ],
        ],

        'v.1.6.3' => [
                'date' => '2026-09-11',
                'new'  => [
                        'Added signed PDF preview links for ACF email templates, allowing recipients to view PDFs without a Google login.',
                        'Added configurable PDF preview link expiration and a shared iframe sandbox filter.',
                ],
                'fix'  => [
                        'Fixed downloads being blocked in documents opened from embedded previews and the preview lightbox.',
                        'Fixed missing trailing slashes and URL parameter encoding in ACF download links on subfolder installations.',
                        'Fixed stale ACF download links by refreshing URLs when formatted field values are retrieved.',
                ],
        ],

        'v.1.6.2' => [
                'date' => '2026-07-30',
                'new'  => [
                        'Added WooCommerce uploaded-file approval workflow.',
                        'Added file download button in WooCommerce order uploaded-file lists.',
                ],
                'fix'  => [
                        'Fixed WooCommerce uploader location rules for product, cart, checkout, order received, and my account pages.',
                        'Fixed usage limits for lightbox preview downloads, ZIP downloads, and ZIP bandwidth tracking.',
                ],
        ],

        'v.1.6.1' => [
                'date' => '2026-07-15',
                'fix'  => [
                        'Fixed Shared Drives files not display issue',
                ],
        ],

        'v.1.6.0' => [
                'date' => '2026-07-07',
                'fix'  => [
                        'Fixed Media Integration did not work properly in list view.',
                        'Fixed files sometimes did not display in the file browser.',
                ],
        ],

        'v.1.5.9' => [
                'date' => '2026-06-22',
                'new'  => [
                        'Added Watermark Protection for images.',
                ],
        ],

        'v.1.5.8' => [
                'date' => '2026-06-18',
                'new'  => [
                        'Added Divi 5 builder compatibility.',
                ],
                'fix'  => [
                        'Fixed private folder module rendering in FluentForm conversational issue.',
                        'Fixed custom app authentication token lost issue after 1 hour.',
                ],
        ],

        'v.1.5.7' => [
                'date'        => '2026-02-12',
                'fix'         => [
                        'Fixed conflicts with the Rank Math SEO plugin.',
                        'Fixed Lightbox preview issue.',
                ],
                'enhancement' => [
                        'Improved overall plugin performance and security.',
                ],
        ],

        'v.1.5.6' => [
                'date' => '2026-01-19',
                'new'  => [
                        'Added Google Drive access modes: App Folder, Specific Folders, or Entire Drive.',
                        'Introduced File Browser module in the Free version.',
                        'Added folder file count display across browser and gallery modules.',
                        'Added lazy loading and background file loading for faster performance.',
                        'Added option to merge files from selected folders.',
                        'Added Photo & File Proofing settings.',
                ],
                'fix'  => [
                        'Fixed pagination issue in the file browser.',
                        'Fixed Office document download links.',
                ],
        ],

        'v.1.5.4' => [
                'date'        => '2025-11-01',
                'new'         => [
                        'Added option to enable/disable sorting for initially selected files.',
                        'Added "Media Preview Mode" (Direct/ Embed) options the module builder settings.',
                ],
                'fix'         => [
                        'Private files display issue for modules.',
                        'Fixed files sorting issue.',
                        'Fixed header disable option not working issue.',
                        'Fixed embed height not working issue.',
                        'Fix extension issue for zip files download.',
                        'Fixed Dokan product edit settings not saving issue.',
                ],
                'enhancement' => [
                        'Improved Tutor LMS integration.',
                        'Improved overall plugin performance and security.',
                ],
        ],

        'v.1.5.3' => [
                'date'        => '2025-07-22',
                'new'         => [
                        'Added option to auto-restore sharing permissions after a set time.',
                        'Added direct folder files display option for the list module.',
                        'Added options to show/hide file duration, size and date in the media player playlist items.',
                        'Added WooCommerce file uploader support for the block-based cart and checkout pages.',
                ],
                'fix'         => [
                        'Fixed Image Preview Size Crop Issue.',
                        'Fixed initial child folders display issue when a single folder is selected.',
                        'Fixed previous folder button showing empty folders.',
                        'Fixed email sharing not working for woocommerce redirect downloadable products.',
                        'Fixed Copy Links not working in the file browser context menu.',
                        'Fixed Slider module output issue.',
                        'Fixed Private folder parent folder, template selection not working in shortcode builder.',
                        'Fix statistics preview data mismatch issue.',
                ],
                'enhancement' => [
                        'Improved WooCommerce file uploader UI and Performance.',
                ],
                'remove'      => [
                        'Deprecated the WooCommerce uploader checkout page location setting.',
                ],
        ],

        'v.1.5.2' => [
                'date' => '2025-06-25',
                'new'  => [
                        'Added manual migration option for the old module shortcodes in the Settings > Tools.',
                ],
                'fix'  => [
                        ' Fixed PDF files Embed error.',
                ],
        ],

        'v.1.5.1' => [
                'date'        => '2025-06-24',
                'new'         => [
                        'Added Review & Approve module.',
                        'Added List module.',
                        'Added bulk import support to enable importing multiple files from Google Drive into the Media Library',
                        'Added Google Drive Upload field support for the FluentForms Conversational Forms.',
                        'Added File Browser module supports for form integrations.',
                        'Added the rotate option in the image lightbox preview.',
                        'Added login screen support for the modules when user needs to login.',
                        'Added private folder share option with user email on private folder creation.',
                        'Added new Performance settings.',
                ],
                'fix'         => [
                        'Fixed media not playing on the track change issue for the Media Player module.',
                        'Fixed Elementor PRO compatibility issues.',
                        'Fix %time% placeholder time zone mismatch issue.',
                ],
                'enhancement' => [
                        'Improved photo proofing for the Gallery module.',
                        'Improved the Media Player module to resume playback from the last played position.',
                        'Improved the Module Builder compatibility and integration with page builders (Elementor, Divi, Gutenberg and Classic Editor).',
                        'Improved the Module Builder compatibility and integrations with the forms.',
                        'Improved overall plugin performance, security, and user experience.',
                ],
                'remove'      => [
                        'Deprecated the View links and Download links modules and merged them into the new List module.',
                ],
                'video'       => 'https://youtu.be/sBRPDDV2A1E',
                'article'     => 'https://softlabbd.com/integrate-google-drive-v1-5-1/',
        ],

        'v.1.5.0' => [
                'date'        => '2025-03-17',
                'new'         => [
                        'Added list style settings for file views and download links.',
                        'Added URL parameter support to refresh (?refresh=1) files in the shortcode module.',
                ],
                'fix'         => [
                        'Fixed file refresh issue in the shortcode module.',
                        'Fixed file sorting issue in AJAX pagination.',
                        'Fixed scrolling issue in the Media Library folder list.',
                ],
                'enhancement' => [
                        'Improved the statistics page.',
                        'Improved overall performance and stability.',
                ]
        ],

        'v.1.4.9' => [
                'date'        => '2025-02-05',
                'fix'         => [
                        'Resolved an issue where search results were not displaying.',
                        'Fixed a problem causing gallery images to not load properly.',
                        'Addressed an issue where the shortcode builder’s configure button was unresponsive in the Divi Builder.',
                        'Corrected an issue with invalid embed URLs.',
                        'Fixed the next/previous buttons not appearing in the media player.',
                        'Resolved extension filter malfunctions in the File Upload module.',
                        'Fixed the zooming issue in PDF lightbox previews.',
                        'Corrected an issue where files were downloading with the wrong extension.',
                        'Fixed an issue preventing large files from downloading properly.',
                        'Resolved a problem where files were not uploading correctly in shared drives.',
                        'Fixed an issue preventing files in shared drives from being deleted, moved, or renamed.',
                ],
                'enhancement' => [
                        'Enhanced the file import process from Google Drive to the WordPress media library.',
                        'Improved the overall performance of the plugin.',
                ]
        ],

        'v.1.4.8' => [
                'date'        => '2024-12-03',
                'fix'         => [
                        'Fixed Divi builder conflicts.',
                        'Fixed search box module design broken issue.',
                ],
                'enhancement' => [
                        'Improved loading pre-loaders animation.',
                ]
        ],

        'v.1.4.7' => [
                'date'        => '2024-11-30',
                'fix'         => [
                        'Fixed folders not sorting properly.',
                        'Fixed statistics email report not sending.',
                        'Fixed media player responsive issue.',
                        'Fixed links not opening in the file inlined view.',
                        'Fixed classic editor conflicts in formidable forms settings.',
                        'Fixed auto-save not working.',
                ],
                'enhancement' => [
                        'Added integration support for Tutor LMS v3.0.',
                        'Improved overall plugin performance and user interface.',
                ]
        ],

        'v.1.4.6' => [
                'date' => '2024-11-11',
                'fix'  => [
                        'Fixed sort by name not working properly.',
                        'Fixed private folders merging issue.',
                ]
        ],

        'v.1.4.5' => [
                'date'        => '2024-11-04',
                'new'         => [
                        'Added password protection for the shortcode modules.',
                        'Added grid playlist style for the media player module.',
                        'Added settings to hide the preview bottom thumbnails.',
                        'Added video type embed, direct option for the media player module and Tutor LMS video.',
                ],
                'fix'         => [
                        'Fixed WooCommerce products import image not setting properly.',
                        'Fixed nonce validation issue for the shortcode modules.',
                        'Fixed Upload module not displaying error messages.',
                ],
                'enhancement' => [
                        'Updated contact form 7 integration to support the latest version.',
                ],
        ],

];
