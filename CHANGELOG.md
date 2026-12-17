# Changelog

All notable changes to Infravo. Every release needs a section here before it is tagged: the release pipeline publishes it as the release notes on GitHub and stops if it is missing.

## [Unreleased]

### Changed
- Dependencies updated (from Dependabot #6 and #8): Laravel 13.46.0 → 13.48.0, Filament 5.12.5 → 5.12.6, `dutchcodingcompany/filament-socialite` 3.3.1 → 3.3.2, `socialiteproviders/microsoft` 4.10.0 → 4.14.1 (Microsoft sign-in), `rmsramos/activitylog` 4.1.1 → 4.1.3 with `spatie/laravel-activitylog` 5.1.8, `leek/filament-right-click` 2.1.2, `monolog/monolog` 3.14.0, `league/commonmark` 2.10.14, `firebase/php-jwt` 7.3.1, and for development `vite` 8.4.3. `composer audit` and `npm audit` report no vulnerabilities.

## [1.0.21] - 2026-12-17

### Security
- **PHP dependencies updated to fix all open security advisories** (35 advisories in 9 packages reported by the daily security scan): Symfony 8.2.0 → 8.2.2 (`http-foundation`, `http-kernel`, `mime`, `mailer`, `routing`, `html-sanitizer`, `error-handler` and other components), `guzzlehttp/guzzle` 8.6.4 → 8.8.1 and `nette/php-generator` 4.2.4 → 4.2.5. Among them: multipart requests that could point uploaded files at any server file, signed URLs that crafted parameter names could change, forwarded headers that let clients choose their IP, HttpCache entries that could be poisoned or made public, e-mail headers that could exhaust memory or send mail to another domain, and HTML sanitizing that could exhaust memory. `composer audit` now reports no advisories.
- **Images rebuilt with the current base images and system packages**, which also picks up the fixes for the high findings of the security scan in `passwd`/`login.defs` (shadow-utils), busybox and `setuptools` in the OCR image as far as the distributions ship them.

### Changed
- Other dependencies updated (from Dependabot #6 and #7): `laravel/mcp` 1.3.0 → 1.4.0, `packstub/filament-flow` 1.7.1 → 1.7.2 (with its published assets), `relaticle/flowforge` 4.4.2 → 4.4.3, `spatie/laravel-medialibrary` 11.23.15 → 11.25.0, `livewire/livewire` 4.4.12 → 4.4.13, and for development `laravel/sail` 1.72.0, `phpunit/phpunit` 13.5.4 and `vite` 8.4.2.

### Added
- **Settings → Modules:** administrators can switch off the parts of Infravo they don't use: Devices, Contracts, Suppliers and service providers, Tasks, Support tickets, Procurement requests, Document approvals, IP Address Management, Software and vulnerabilities, Budgets, Invoice inbox, Calendar, and Workflows and scripts. All modules stay on after the update.
- A switched-off module is closed for every user, super admins included. Its pages disappear from the navigation, the settings menu, search and the dashboard, and opening them directly is refused. Its entries leave the calendar, its tickets and requests leave the support portal, and its resources are refused by the API and MCP server.
- A switched-off module also stops its background work: deadline reminders for its records, procurement and document reminders, contract charges, the invoice mailbox, the SAP sync of procurement requests, automatic tasks from the Active Directory sync and, for software, the Intune software sync, the BSI advisory check and the CVE import. Switching off the calendar also switches off the calendar subscription.
- Data of a switched-off module is kept, and records elsewhere keep pointing at it (a contract keeps its supplier). Switching the module on again brings everything back as before.

### Upgrade notes
- No database, `.env`, Compose or CLI changes. All modules stay switched on.

## [1.0.20] - 2026-12-17

### Security
- **Rebuilt images with fixed system packages.** The daily security scan found critical vulnerabilities in system packages of the published images that the distributions have already fixed. This release is the same application as 1.0.19, rebuilt with the fixed packages:
  - `linux-libc-dev` 6.12.121-1 → 6.12.122-1 in the image `infravo` (CVE-2026-145924, CVE-2026-146213)

### Upgrade notes
- Only the images were rebuilt: no database, `.env`, Compose or CLI changes.

## [1.0.19] - 2026-12-15

### Added
- **Devices: new status "Out of sync".** Devices from Intune that are "In use" switch to "Out of sync" when their last check-in with Intune ("Last seen") is more than 30 days ago, and back to "In use" after their next check-in. This is checked at every Intune device sync, also for devices Intune no longer reports. Devices "In stock", "In repair" or "Retired" are left alone, and devices without Intune are never changed. Every change is recorded in the change log. The status is shown in red in the device list and on the dashboard, can be filtered and also set by hand; for an Intune device, the next sync sets it again from the last check-in.

### Changed
- **Vulnerability matches count only devices in use.** The number of installations of a match counts only devices with the status "In use", so devices that are in stock, in repair, retired or out of sync no longer add to it. This applies to the "Inst." column in Software → Vulnerabilities, the "Installations on devices in use" column on the CVE page and the number on the "Devices" tab of a match page. The "Devices" tab now shows each device's status and by default lists only devices in use; the filter "Device in use" also shows the others.

## [1.0.18] - 2026-12-09

### Added
- **Software → software page:** a new first tab "Vulnerability matches" lists the BSI advisories and CVEs matched against this software, of every status, with criticality, exploitation, match quality, publication date and status as in the vulnerability list; matches can be reviewed right there. The tab shows the number of open matches.
- **Device page:** a new tab "Vulnerability matches" lists the matches of all software on the device, whether entered by hand or reported by Intune, with the versions installed on this device and whether each one is affected; matches can be reviewed right there. The tab shows the number of open matches.
- **Software → Vulnerabilities:** every match now has its own page (click a row) with the advisory or CVE, rating, match details and review, plus a "Devices" tab listing every device with the software: device, responsible person, installed version, origin and last check-in. For CVEs, each installed version is checked against the affected version ranges and marked "Affected", "Not affected" or "Unclear"; BSI advisories name no versions, so their versions are shown without a check. The match can be reviewed on the page.
- **Contracts: minimum term.** Contracts have a new optional field "Minimum term until" for contracts that run on until cancelled after a minimum term, such as mobile contracts that extend every month. It is shown on the contract page (also under the notice deadline: "Open-ended, minimum term until …"), as an optional column in the contract list, in the change log, in the Excel/CSV import (column "Minimum term until" / "Mindestlaufzeit bis") and in the API (`minimum_term_ends_on`). It must not be before the start or after the end of the contract. The notice deadline, reminders and the calendar still only use the contract end.
- **Settings → General → Sign-in:** "Sign out after inactivity" sets how long users stay signed in without activity: 2, 8 or 12 hours, 1 day, 7 or 30 days. Without a selection the server default applies as before (`SESSION_LIFETIME` in `.env`, 2 hours). The setting applies to both panels from the next page load.

### Changed
- **No more automatic tasks for vulnerabilities.** Creating a task for every urgent vulnerability match is now off by default and is switched off by the update. The tasks it created so far are deleted (each deletion is recorded in the change log); tasks created by hand stay. Matches, the "Vulnerabilities" list and the e-mail notifications to the IT role are unchanged. The feature can be switched on again under Settings → Software → "Create tasks automatically for urgent matches".
- **CVE catalog → CVE page:** the affected products and the matches in software in use are now tables. Affected products show manufacturer, product and versions; matches show the software (linking to the match's page with its devices), the number of installations, the version check and the status.
- **Dependencies updated** (minor and patch versions only): Laravel 13.44.1 → 13.46.0, Livewire 4.4.10 → 4.4.12, Guzzle 8.6.0 → 8.6.4, the Symfony components 8.1 → 8.2, Carbon, league/csv, league/uri, league/commonmark, Spatie Media Library, firebase/php-jwt and the Filament plugins Socialite, Right Click and Flow; for the build, Vite 8.4.0 → 8.4.1. Filament and PHP stay unchanged.
- **For maintainers:** Dependabot no longer proposes new PHP minor or major versions for the images, only patch releases of the current one; PHP 8.6 is adopted by hand once all extensions support it.

### Fixed
- **Software manufacturer from Intune:** Intune reports the publisher of some apps as the subject of their signing certificate, e.g. "CN=Adobe Inc., OU=Acrobat DC, O=Adobe Inc., L=San Jose, S=California, C=US". Infravo now keeps only the manufacturer ("Adobe Inc."): the organisation, otherwise the certificate's name without Apple's "Developer ID Application:" prefix and team ID. Manufacturers already stored in this form are corrected during the update; other manufacturers stay unchanged. Vulnerability matching, which also compares "manufacturer + product name", benefits as well.

### Upgrade notes
- The update deletes the tasks created automatically for vulnerability matches (see Changed) and switches the feature off.

## [1.0.17] - 2026-12-08

### Added
- **Security monitoring (for maintainers):** a daily GitHub Actions scan checks the images of the current stable release and the Composer and npm dependencies, keeps one issue labelled `security-scan` up to date and closes it when everything is clean. When the only critical findings are system packages that already have a fix, it publishes a patch release with rebuilt images by itself (only while `main` has no other changes since that release). Dependabot opens weekly grouped update pull requests. See RELEASING.md, section 8.

### Changed
- **Images:** the web and OCR images now also install the current security updates of their system packages at every release, like the app and updater images; the OCR image did not update them before.

### Fixed
- **Software import from Intune:** reading the installed apps of a device failed with HTTP 400 for every device, so no software was imported. Microsoft Graph only offers a device's installed apps in its beta API; Infravo asked the v1.0 API, which does not know this endpoint. No permission is missing: `DeviceManagementManagedDevices.Read.All` (application permission) stays enough. Devices that failed are read again at the next run.
- **Settings → Software & vulnerabilities:** the last error now also shows Microsoft's own explanation (error code and message), e.g. "Microsoft says: BadRequest: …".

### Upgrade notes
- No database, `.env`, Compose or CLI changes. After the update, "Sync software now" under Settings → Software & vulnerabilities reads the installed apps of all Intune devices right away.

## [1.0.16] - 2026-12-08

1.0.14 and 1.0.15 were tagged but never published: the vulnerability scan of the release stopped them because of the Debian package below. All their changes are part of this release.

### Security
- **App image:** the Debian packages of the app image are now updated during the build, as the web and updater images already were. This installs `linux-libc-dev` 6.12.121-1 from Debian's security updates (DSA-6688-1), which fixes the critical kernel advisories CVE-2026-139281 and CVE-2026-143150 the release scan found in the base image's 6.12.118-1. The package only contains kernel headers; the container uses the host's kernel, so running installations were not exposed through it.
- **Filament updated from 5.12.0 to 5.12.5.** This fixes the Filament security advisories of 28 November 2026, among them: mounted action authorization could be bypassed, RichEditor input could allow JavaScript execution and its attachment checks could expose private files, malformed login input could disclose registered e-mail addresses, formula injection protection in exports could be bypassed, hidden pivot attributes could be exposed, and notification payloads could cause resource exhaustion. Only the Filament packages were updated.
- A consequence of the stricter action checks: an action that is a link can no longer be opened as a dialog by a crafted request. On the task detail page, "Edit" opens the task's edit page, as it did before in the browser; its unused dialog setup was removed.
- Comments with malformed editor content are still rejected without being saved; the message is now "Please enter a comment." because Filament clears such content before Infravo checks it.

### Added
- **Settings → Software & vulnerabilities:** new status of the software import from Intune, updated every 15 seconds: how many Intune devices are up to date and how many are waiting, the last run (devices read, failed, changes) and the last error. A refused request (HTTP 401 or 403) is explained: the app registration needs the application permission `DeviceManagementManagedDevices.Read.All` (type "Application", not "Delegated") with admin consent. Before, a failed request was only counted and the reason was not shown anywhere.
- **"Sync software now"** button in the same place: reads the installed apps of all Intune devices again in the background, without waiting for the 6-hour interval.
- **Device list tabs:** above the device table, a tab for every device type that has devices, with its icon and number of devices, plus "All devices". The "Device type" filter is replaced by the tabs.
- **Device type icons:** device types have an icon (Settings → Device types), chosen from a list (computer, server, storage, network, Wi-Fi, firewall, smartphone, tablet, desk phone, printer, scanner, display, camera, UPS and more). The built-in types have a matching icon until another one is chosen; own types show a cube. The icon appears in the device table and on the tabs.
- **Device list "Last seen":** new column with the date and time of the device's last check-in with Intune, sortable. Devices without Intune show "—".
- **Service accounts:** users have a new switch "Service account" (Users → edit). It is meant for accounts of integrations such as the API, MCP or a scanner rather than a person. Service accounts no longer appear in the people dropdowns: assigned employee on devices, user account on handover protocols, responsible person on tasks, person when starting a process from a template, responsible agent on tickets, department approvers, approvers of documents, procurement requests and hardware requests, accounting and approving manager. Where a service account is already selected, it stays shown and can be saved until it is changed. Sign-in, roles and API tokens are unaffected. The user list shows the account type and can be filtered by it; changes to the switch are recorded in the change log.

### Changed
- **Software import from Intune is faster and stops on errors:** each run of the software import now works through batches of 25 devices for up to 100 seconds instead of one batch, so the first import of a larger fleet finishes in minutes rather than hours. An error that affects every device (missing permission, failed sign-in, throttling, Intune unreachable) now ends the run instead of being repeated for each device; a device Intune no longer knows (HTTP 404) is skipped.
- **Device list:** "Responsible" now comes before "Device type"; "Location" is hidden by default and can be shown again in the column selection; the status "In use" is green.
- **Origin of devices:** "Intune · automatic", "Procurement · automatic" and "Workflow · automatic" are now just "Intune", "Procurement" and "Workflow".
- **Asset tags of Intune imports:** devices imported from Intune now get a short asset tag of the same length for every device: "INT-" and 8 characters, e.g. `INT-K7Q2M9XD`, instead of "INT-" and a 26-character ID whose first characters were the same on every device. The 8 characters are a hash of the serial number, salted with the installation's app key, so the serial number cannot be read from the tag or used to guess it. They leave out look-alikes (no 0/O, 1/I/L). Without a usable serial number (missing or a placeholder such as "To be filled by O.E.M."), or in the rare case that the tag is already taken, the 8 characters are random.

### Upgrade notes
- **Existing Intune asset tags are replaced:** the update gives every asset tag still in the old long form (`INT-` and 26 characters) the new form. Tags you changed by hand are left alone. The old tag stays visible in the device's change log. If long tags are already printed on labels, reprint them or search for the old tag in the change log.
- Three database migrations: the new columns `users.is_service_account` and `device_types.icon`, and the replacement of the long Intune asset tags. They run automatically during the update. Existing users are people until they are marked as service accounts.
- No `.env`, Compose or CLI changes.

## [1.0.13] - 2026-12-04

### Added
- **Install as an app:** the IT app (`/app`) and the support portal (`/support`) now have a web app manifest, so Chrome, Edge and Safari offer to install them as apps with their own window, name and icon ("Install app", or "Add to Home Screen" on iPhone and iPad). Each panel installs as its own app; the support portal's name ends in "Support".
- **Settings → Web app:** new section for the installed app's name, short name (below the home screen icon, up to 12 characters), description, title bar colour and start screen colour, and for an own app icon. The icon must be square and at least 512 × 512 pixels (PNG, JPEG or WebP, up to 4 MB); the sizes for Android, Windows, macOS and iOS are created from it. Without own values, the app name from Branding and the Infravo icon are used.

### Changed
- **Settings:** "Settings" in the menu now opens the first entry of the settings menu (System updates for administrators) instead of Branding.

### Fixed
- **Roles and permissions:** roles created in the role editor had no effect: the IT app and the support portal only opened for the built-in role names, and almost every permission check also required that access. A user with an own role, however many permissions it had, could not sign in ("These credentials do not match our records"). Now any permission of the IT app opens the IT app, and a support portal permission (own tickets, own procurement requests, approving hardware requests) opens the support portal. The built-in roles work as before.
- **Role editor:** it now only offers permissions that take effect. Removed: Restore, Force delete, Replicate, Reorder and similar actions that no area has; the dashboard widgets (they follow the read permission of their area); and the areas reserved for super admins (users, job titles, settings, workflows, secrets, Intune scripts, custom fields, files, application logs, workflow runs). Added: "Audit log: export", "Audit log: verify the hash chain" and "System updates: install updates", which were checked but could not be granted.
- **Departments, device types, task templates, e-mail templates and invoice routing rules** now follow the role's permissions; before, only super admins could open them.
- **Roles** can be read with the role permissions, but only super admins create and change roles, because whoever edits roles could grant their own role any permission.
- **Approvers:** hardware request and procurement approvers now come from the permissions "Approve:SupportTicket" and "Approve:ProcurementRequest" alone; before, they also needed the role names `support_approver` or `procurement_management`. Super admins do not become approvers.
- **Sign-in with e-mail and password:** an account with the correct password but no role for the area now gets a clear message instead of "These credentials do not match our records": "This account has no access yet. An administrator has to assign it a role." An account that only has access to the other area (IT app or support portal) is told where to sign in instead. A wrong password still gets the general message.
- **Users:** the Roles field explains that a user without a role cannot sign in, and which roles open the support portal and the IT app.

### Upgrade notes
- No `.env`, Compose or database changes. Browsers only offer installation over HTTPS (or on `localhost`).
- **Check your own roles:** roles created in the role editor take effect with this update. Users with such a role can now sign in and see what the role allows. Review the permissions of own roles, especially "Approve:SupportTicket" and "Approve:ProcurementRequest", which now make a user an approver without a special role name.

## [1.0.12] - 2026-12-04

### Added
- **Settings → SSO → Entra ID:** new option "Create users at their first sign-in" (off by default). When it is on, someone from the configured tenant who has no Infravo user yet gets one at their first Microsoft sign-in, with the name and e-mail address from Entra (the mailbox address, otherwise the user principal name) and the role chosen under "Role for new users". Without a role, the user is created and linked but cannot sign in until an administrator grants a role. Super admin cannot be chosen as the role for new users.
- With the option on, an Entra account whose e-mail address matches an existing Infravo user is linked to that user at the first sign-in, and the user keeps their roles. Super admins and users already linked to another Entra account are never linked this way; they are still linked with `infravo artisan infravo:link-sso`. Created users and links are recorded in the change log.
- **Login pages:** with Entra ID sign-in enabled, both login pages (IT app and support portal) show only the Microsoft button at first, now with the Microsoft logo; the e-mail and password form opens with the link "Login with Username & Password" below the button. Without Entra, the login pages are unchanged.
- **Settings → SSO → Entra ID:** new field "Sign-in button text" to change the text of the Microsoft button. Empty uses the new default "Sign in with Microsoft" (German "Mit Microsoft anmelden"); before, the button said "Microsoft Entra ID".
- **API tokens:** "Valid for" has the new choice "Never expires". Such a token stays valid until it is revoked; the dialog reminds you to revoke it when it is no longer needed, and the token list shows "Never" as its expiry. The audit log records the token without an expiry.

### Fixed
- **Microsoft Entra ID sign-in:** a refused sign-in now says "This Microsoft account has no access here. An administrator has to link it or grant it a role." (in German as well) instead of the misleading "Your email is not part of a domain that is allowed." Infravo has no domain check. The refused attempt is written to the application log with the account's Entra object ID and e-mail address, so an administrator can link it with `infravo artisan infravo:link-sso --user=USER_ID --subject=OBJECT_ID`.

### Upgrade notes
- **If Entra ID sign-in is enabled,** the login pages change right after the update: only the Microsoft button (now "Sign in with Microsoft") is shown at first, and the password form opens with "Login with Username & Password". Tell users who sign in with a password. The old button text can be restored under Settings → SSO → Entra ID → "Sign-in button text".
- Automatic user creation stays off until it is switched on. Existing API tokens keep their expiry dates.
- No `.env` or Compose changes and no database migrations; CLI 1.0.6 is still sufficient.

## [1.0.11] - 2026-12-03

### Added
- **Network → Subnets:** IP addresses can be created, edited and deleted directly in the table on a subnet's detail page, in a dialog with the same fields as the IP address form. "New IP address" preselects the subnet and suggests the next free static address; "Create & create another" keeps the subnet and allocation type and suggests the following free address. Several addresses can be selected and deleted together; addresses still assigned to a device are kept, as in the IP address list. The buttons appear only with the permission to create, edit or delete IP addresses.

### Changed
- **External Service Providers:** the list no longer has the Contact persons column. The number of contacts stays; the contact persons themselves are listed on the provider's page.
- **Network → Subnets:** on a subnet's detail page the Subnet, Address range and Connection cards sit side by side at the top, all the same height, with the IP allocation ranges below them across the full width. Before, the cards formed a column on the right and left empty space next to the short ranges table. On narrower screens the cards are stacked.

### Fixed
- **IP addresses** are sorted numerically instead of as text: 192.168.15.2 now comes before 192.168.15.10, IPv4 addresses before IPv6. This applies to the IP address list, the subnet page, the IP address selection in the device form, and `sort=address` in the REST API and the MCP server.
- Labels in the cards of detail pages (e.g. "Description") could run into their value when the card was narrow. They now wrap between words instead.

### Upgrade notes
- The update adds a sort column to the IP addresses and fills it for all existing addresses; nothing needs to be done.
- No `.env` or Compose changes; CLI 1.0.6 or newer is enough, as before.

## [1.0.10] - 2026-12-02

### Added
- **Network → Subnets:** the detail page lists the subnet's IP addresses in a table with search (address, hostname, function, MAC address, device, note) and the status and allocation type filters. A click on a row opens the address. Shown to users who can see IP addresses.
- **Network → IP addresses:** select several addresses with the checkboxes and delete them together (Bulk actions → Delete selected). Addresses still assigned to a device are kept, and the message says how many. Needs the permission to delete IP addresses.
- **Settings → Branding → Show app icon and app name in the menu:** with an own logo, the top of the menu can show the app icon with the app name instead of the logo. Without an own app icon, the default icon is used. The sign-in page, e-mails and documents keep the logo.
- **Network → IP addresses:** a Subnet filter that takes one or more subnets, listed with name and CIDR. It is shown to users who can see subnets.

### Changed
- **Menu:** a click on the logo (or the app icon and name) at the top of the menu collapses it to a narrow icon bar and expands it again; on phones it opens the menu. It no longer leads to the dashboard, which stays in the menu. Collapsed, the menu takes only the width of the icon bar, the page uses the freed space, the icons are centred and show their name as a tooltip, and the menu no longer opens when the pointer moves over it. The notification bell moved to the right end of the menu header, where the collapse button used to be, and is hidden while the menu is collapsed.
- **Settings:** System updates is the first item of the settings menu. "Settings" still opens Branding.
- **IP addresses:** a DHCP Fixed address can lie in any allocation range of its subnet, static or DHCP. Before, it had to be in a DHCP range. Addresses outside every range are still rejected. The suggested free address still comes from the DHCP ranges first and, if there is none or it is full, from the static ranges. This applies to the form, the spreadsheet editor, imports, the REST API and the MCP server.
- **Tables** show 25 rows per page by default instead of 10. A different choice in the page-size selector (5, 10, 50 …) still applies until you sign out.

### Removed
- The add-on that opened the collapsed menu on hover (`vitisstudio/filament-hover-sidebar`) together with the icon set it pulled in; the menu now uses Filament's own collapsible sidebar.

### Fixed
- Collapsing the menu only hid the labels: the menu kept its full width and covered part of the page.
- The "IP addresses" button on a subnet's detail page opened the list of all addresses. It now opens the list with that subnet's tab selected.

### Upgrade notes
- No database, `.env` or Compose changes; CLI 1.0.6 or newer is enough, as before.
- Bulk deletion of IP addresses uses the existing permission to delete IP addresses; no new permission has to be granted.

## [1.0.9] - 2026-12-01

### Changed
- **Search** opens as a command panel in the middle of the screen: click Search in the sidebar or press ⌘K / Ctrl+K anywhere, move through the results with the arrow keys, open one with Enter, close with Esc. It finds more than titles: IP addresses by hostname, function, MAC address and device; devices by asset tag, serial number, network name, MAC and IP address; subnets by CIDR, VLAN name and interface; suppliers, contracts and users by e-mail, customer or contract number. Results show a short detail line, e.g. the subnet and device of an IP address.
- **Network → IP addresses:** the subnet tabs sit closer to the table. When there are more tabs than fit, a thin scrollbar floats over their bottom edge while the pointer is over them; it can be dragged.
- **Scrollbars:** vertical scrollbars (page, sidebar, lists, dialogs) no longer take up space. A thin bar floats over the right edge of the area under the pointer and can be dragged. Firefox keeps its own thin scrollbar.

### Fixed
- The search in the sidebar showed no results: they were cut off below the search field and hidden behind the navigation.

## [1.0.8] - 2026-12-01

### Changed
- **Network → Subnets:** VLAN ID, VLAN name, interface and port each have their own column instead of sharing a cell. Every column except the name can be hidden with the column selector; IP version, location and port start hidden.
- **Network → IP addresses:** the subnet tabs show only the subnet name; the address range appears as a tooltip.

### Fixed
- Tables could get a scrollbar of their own that scrolled only a few pixels: the row action button ("⋮") stuck out of the last row. It now fits the row.
- The page always reserves room for its scrollbar, so the content width no longer changes when a long list (e.g. 50 rows per page) makes the page scrollable.
- Tab bars with more tabs than fit (e.g. many subnets) can be scrolled sideways with the mouse wheel and show a thin scrollbar. Before, they could only be scrolled with a trackpad or Shift and the wheel.

## [1.0.7] - 2026-12-01

### Added
- **Network → Subnets:** new fields IP assignment (Static, DHCP, DHCP and static), port, interface, VLAN ID and VLAN name. The detail page calculates subnet mask, usable address range, network and broadcast address from the CIDR.
- **Import subnets** (Network → Subnets): XLSX, CSV or TSV with a mapping step in which you pick the file column for each field; common headers such as "IP Subnetz", "IP Adresszuweisung" or "VLAN Beschreibung" are preselected. The subnet can be given as CIDR or as network address plus a subnet mask column. Existing subnets with the same CIDR are updated, rows without a subnet (e.g. a WAN line) are skipped, and calculated columns in the file are not needed.
- **Import IP addresses** (Network → IP addresses): each address goes to the most specific subnet that contains it. Rows that only contain an address are skipped (switchable), new addresses get a selectable allocation type (Static by default), and addresses with a hostname, function or MAC address are marked as assigned.
- **IP addresses:** new fields Hostname and Function for hosts that are not devices in the inventory. Both fields are available in the REST API and the MCP server, as are the new subnet fields.
- Imports find the real header row when a sheet starts with a title or notes above the table.

### Changed
- **IP addresses:** a new address needs either a device or a hostname. Previously the form and the API always required a device, so hosts outside the inventory could not be recorded.

### Upgrade notes
- The update adds database columns for the new fields; existing data is kept.
- Importing subnets needs the new permission `Import:Subnet` (together with create and update), which can be granted under Settings → Roles. Super admins have it automatically.
- Old Excel files (`.xls`) are not supported; save them as `.xlsx` first.

## [1.0.6] - 2026-12-01

### Changed
- **Settings → System updates:** starting an update no longer asks you to type the target version; your password is enough. Users who only sign in via SSO have no password in Infravo and just confirm. Rolling back still requires typing the confirmation word.
- **Backups are encrypted whenever a passphrase is configured.** Set `INFRAVO_BACKUP_PASSPHRASE` (or, stricter, `INFRAVO_BACKUP_PASSPHRASE_FILE` pointing to a file below the installation folder) in `.env`. Every backup then uses it: scheduled ones, those started in the interface, the backup before an update and the safety copy before a restore. Restoring an encrypted backup uses the same passphrase without asking.

### Fixed
- A backup passphrase in `.env` was ignored, so backups started in the interface stayed unencrypted. Previously the CLI only read it from the environment of the shell, which the updater container does not have.

### Upgrade notes
- Requires CLI 1.0.6. An update started in the interface runs in the updater of 1.0.6, so with a passphrase in `.env` the backup before this update is already encrypted. An update started with `infravo update` updates the CLI first.
- **Scheduled backups** run the CLI installed on the server (`/usr/local/bin/infravo`), which an update in the interface does not replace. Run `infravo self-update` once on the server so they use the passphrase from `.env` too.
- No database or `.env` changes are required; the passphrase keys are optional.

## [1.0.5] - 2026-12-01

### Added
- **Settings → System updates:** "View changes" opens the change list in a window instead of linking to GitHub. It shows every version between the installed one and the latest, so skipped releases are included. A button opens the release on GitHub.
- **Settings → Branding → Show app name in document headers:** a separate option that prints the app name below the logo in e-mails and in documents such as the handover protocol (PDF). It is off by default, so existing documents do not change.
- Releases include their `CHANGELOG.md`, covered by the signed checksums. The update check downloads it and checks it against the checksum before the interface shows it; offline bundles carry it as well.

### Changed
- With an own logo, the app name now appears below the logo in small gray type instead of next to it, in the menu and on the sign-in page. The option is now called "Show app name below own logo". On phones, the top bar shows only the logo.
- E-mails follow the new document header option instead of the menu option. With an own logo, the app name no longer appears in e-mail headers until that option is switched on.
- Slim scrollbars (5 px) in light and dark mode throughout the interface.
- With an own logo, the expanded menu shows only the logo, with a small button on the right to collapse the menu. The app icon appears only when the menu is collapsed to the narrow bar.

### Fixed
- With "Show app name" switched off, the menu showed the app icon and the logo next to each other instead of only the logo.
- The update check in the interface warned "cosign is not installed", even when cosign was installed on the server. The check runs in the updater container, which now includes cosign. Release signatures are therefore also checked for updates started in the interface.
- Empty tables: the "No records" area below the column headers no longer has rounded top corners, so it joins the header line cleanly.
- The signature check no longer depends on the capitalization of the GitHub organization. Previously, a correctly signed release would have been rejected as soon as cosign was available in the updater.

### Upgrade notes
- The change list in the window appears from the next release on. The update to this version still links to GitHub, because the update check runs in the updater of the installed version.
- No database or `.env` changes. CLI 1.0.3 or newer can install this release directly; the updater image is replaced as part of the update.

## [1.0.4] - 2026-12-01

### Changed
- **Settings → Integrations → SSO** combines Microsoft Entra ID and Active Directory on one page with two tabs. Old links to the separate pages (`?section=entra`, `?section=directory`) open the matching tab, and saving keeps the open tab.
- The settings menu entry for the SIEM is now called "SIEM" instead of "SIEM (Wazuh)". Any syslog receiver works; Wazuh remains the documented example.
- Every page in the settings area has breadcrumbs starting with "Settings" and uses its own name as heading (e.g. "Branding" instead of "Settings"). The header now has the same height on all settings pages, so the content no longer jumps when switching between them.
- Short descriptions under the heading of the audit log and the application logs moved into the page content for the same reason.
- Buttons in the page header stay on one line on wide screens instead of wrapping into a second row.

### Upgrade notes
- No database or configuration changes. CLI 1.0.3 or newer can install this release directly.

## [1.0.3] - 2026-11-30

### Changed
- `infravo restore` and the automatic rollback after a failed update first import every backup into a temporary database on the same MySQL server. Only if that import succeeds is the current database replaced. If it fails, the restore stops, the current data stays untouched, and the message says how to start Infravo again.
- The trial import refuses backups that would write into any database other than the one being restored.

### Upgrade notes
- Requires CLI 1.0.3; older CLIs update themselves before running the update.

## [1.0.2] - 2026-11-30

### Fixed
- The rollback after a failed update could drop the database and then fail to restore it (`ERROR 3546 … GTID_PURGED`). Backups are now created with `--set-gtid-purged=OFF`, and restore and verification remove that statement from older backups too.
- Updating from 1.0.0 failed the health check because the old CLI still checked `/infravo/login`. Old `/infravo/…` addresses now redirect permanently to `/app/…`, so bookmarks, e-mail links and older CLIs keep working.

### Changed
- The last German messages of the server CLI are now in English.

### Upgrade notes
- Requires CLI 1.0.2; older CLIs update themselves before running the update.

## [1.0.1] - 2026-11-30

### Changed
- The IT panel moved from `/infravo` to `/app`. This covers all panel pages, sign-in, SSO callbacks and file links.
- **Entra ID:** update the redirect URI in the app registration to `https://<your-host>/app/oauth/callback/microsoft`.
- Error messages in the production Compose file are now in English.

## [1.0.0] - 2026-11-30

First public release.

### Added
- **IT asset management:** devices, software and licenses, contracts, suppliers and procurement requests, with handover protocols (PDF), custom fields and file attachments.
- **Microsoft integrations:** Entra ID sign-in (SSO) with profile photos, device and software import from Intune, PowerShell via Intune Remediations, an invoice mailbox in Microsoft 365, and an employee sync from an on-premises Active Directory.
- **Vulnerabilities:** BSI (CERT-Bund) advisories and NVD/CIRCL CVEs matched against the installed software, with CISA KEV and EPSS, notifications and automatic tasks.
- **Invoice inbox:** mailbox and upload, local text recognition (OCR), review, routing rules and document approvals.
- **Support:** employee portal with tickets, attachments, hardware approval and article suggestions from Outline.
- **Tasks:** Kanban board with checklists and recurrence, and onboarding/offboarding from templates.
- **Network:** subnets and IP addresses with allocation ranges.
- **Automation:** workflow builder with date, schedule and webhook triggers.
- **Administration:** roles and permissions, change log, tamper-evident audit log with SIEM forwarding, authenticator app with recovery codes, and all settings in the panel.
- **API and MCP server** with personal tokens.
- **Interface** in English and German, chosen per user.
- **Server CLI and installer:** `infravo install`, `update`, `rollback`, `backup`, `restore`, `doctor` and offline bundles; signed multi-arch images (amd64, arm64) and release channels (`stable`, `beta`).

[Unreleased]: https://github.com/Infravo/Infravo/compare/v1.0.21...HEAD
[1.0.21]: https://github.com/Infravo/Infravo/compare/v1.0.20...v1.0.21
[1.0.20]: https://github.com/Infravo/Infravo/compare/v1.0.19...v1.0.20
[1.0.19]: https://github.com/Infravo/Infravo/compare/v1.0.18...v1.0.19
[1.0.18]: https://github.com/Infravo/Infravo/compare/v1.0.17...v1.0.18
[1.0.17]: https://github.com/Infravo/Infravo/compare/v1.0.16...v1.0.17
[1.0.16]: https://github.com/Infravo/Infravo/compare/v1.0.13...v1.0.16
[1.0.13]: https://github.com/Infravo/Infravo/compare/v1.0.12...v1.0.13
[1.0.12]: https://github.com/Infravo/Infravo/compare/v1.0.11...v1.0.12
[1.0.11]: https://github.com/Infravo/Infravo/compare/v1.0.10...v1.0.11
[1.0.10]: https://github.com/Infravo/Infravo/compare/v1.0.9...v1.0.10
[1.0.9]: https://github.com/Infravo/Infravo/compare/v1.0.8...v1.0.9
[1.0.8]: https://github.com/Infravo/Infravo/compare/v1.0.7...v1.0.8
[1.0.7]: https://github.com/Infravo/Infravo/compare/v1.0.6...v1.0.7
[1.0.6]: https://github.com/Infravo/Infravo/compare/v1.0.5...v1.0.6
[1.0.5]: https://github.com/Infravo/Infravo/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/Infravo/Infravo/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/Infravo/Infravo/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/Infravo/Infravo/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/Infravo/Infravo/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Infravo/Infravo/releases/tag/v1.0.0
