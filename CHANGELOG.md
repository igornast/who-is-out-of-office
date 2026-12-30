# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).


## [0.5.0] — 2026-12-30

### Added

- Move remaining hardcoded UI strings into translations (#128) ([28ceb9f](https://github.com/igornast/who-is-out-of-office/commit/28ceb9f02a813df5665f9d2cb25851cd9c3155ed))
- Throttle password login attempts (#126) ([919fd0e](https://github.com/igornast/who-is-out-of-office/commit/919fd0e7fc56ecd3fd34df3c9dd625e46e699dca))
- Show EasyAdmin lists as cards on phones (#121) ([76598a9](https://github.com/igornast/who-is-out-of-office/commit/76598a9a29c82f7d4078c0b89486717b4f9329fd))
- Redirect used invitation links to the login page with a notice (#120) ([7477b8e](https://github.com/igornast/who-is-out-of-office/commit/7477b8eada19c067a4a4bc8e40fc96066625c569))
- Add MCP endpoint with OAuth 2.1 authorization (#115) ([c4ef92d](https://github.com/igornast/who-is-out-of-office/commit/c4ef92dac610c4c1acfa72d2092655a3ed808086))
- Add SLACK_ENABLED to run without Slack (#118) ([c824087](https://github.com/igornast/who-is-out-of-office/commit/c824087e180e52dd9548d218059cd0646f5b8640))
- Downscale profile photos and strip EXIF on upload (#116) ([c2e53d7](https://github.com/igornast/who-is-out-of-office/commit/c2e53d7b0ea663766642b83d0fe914c63c859224))
- Sync public holidays for the current and the next year (#110) ([11cffe1](https://github.com/igornast/who-is-out-of-office/commit/11cffe1200a6dc5ab43ea8a2cbcb041821898d60))
- Role checkboxes instead of typed ROLE_ codes on the user form (#89) ([fc103fb](https://github.com/igornast/who-is-out-of-office/commit/fc103fb57601bc5a8027f962610ecffcb332d708))
- Set slack status on public holidays (#78) ([cf2571a](https://github.com/igornast/who-is-out-of-office/commit/cf2571abedc86c0f215eb5b6d330c227a12dbedb))

### Fixed

- Check permissions for Slack decisions and leave request pages (#159) ([db3c97e](https://github.com/igornast/who-is-out-of-office/commit/db3c97e2a1170ca5c3c1f867d3e751e4be4d4358))
- Keep inactive holiday calendars working for users who already have them (#155) ([13550de](https://github.com/igornast/who-is-out-of-office/commit/13550de331f3d0e88e6a0eb25e8a75f146ed8f6f))
- Give users without a region only national holidays (#154) ([4ed9b6e](https://github.com/igornast/who-is-out-of-office/commit/4ed9b6ec82a32338f1e161702a18288b07554cc1))
- Show a message for dead password reset links instead of a 404 (#153) ([c751965](https://github.com/igornast/who-is-out-of-office/commit/c751965cacdd9602289120a1c3124a8324bdb7f3))
- Show the title once on the balance history and what's new pages (#152) ([9203cde](https://github.com/igornast/who-is-out-of-office/commit/9203cde4ce27fa6fc988b38c893f5655b222c9bc))
- Stop dead invitation links from creating database sessions (#151) ([56b18f1](https://github.com/igornast/who-is-out-of-office/commit/56b18f1e7d49b4ab9b43ab197997eb9a1c2c345d))
- Show success messages on the login page (#148) ([f30e48a](https://github.com/igornast/who-is-out-of-office/commit/f30e48a5e67bb1c8ec44310c8a15a63123c089af))
- Remove the sidebar-coloured box behind flash toasts (#146) ([c7a3f86](https://github.com/igornast/who-is-out-of-office/commit/c7a3f86342510c42fda74aaa2aff1127a97d1c89))
- Email employees when their requests are approved or rejected in bulk (#147) ([9f9e2a0](https://github.com/igornast/who-is-out-of-office/commit/9f9e2a096daf0dc0e1bc7a8b6910fb918d080108))
- Keep modal buttons in view and stretch the footer to the edges (#145) ([27d2eb6](https://github.com/igornast/who-is-out-of-office/commit/27d2eb6306ad92529867c3782c6fd3adb64b311c))
- Keep indirect reports when a calendar feed goes from Auto to Custom (#141) ([9f1bb4f](https://github.com/igornast/who-is-out-of-office/commit/9f1bb4f9643492366f95c2f1eb20a12c9c37ee32))
- Say that Auto holidays include your team's countries (#140) ([3801612](https://github.com/igornast/who-is-out-of-office/commit/3801612c12bec9b14605e52e4cf539260cb25053))
- Make the holiday count badge readable in dark mode (#130) ([3bf75f5](https://github.com/igornast/who-is-out-of-office/commit/3bf75f56e7e539e85acc0b7caf98c9f27b3be865))
- Clear the admin photo URL when the photo is removed (#112) ([1a5f5d5](https://github.com/igornast/who-is-out-of-office/commit/1a5f5d5faaf834094cc0e00f554b29a22b2615c9))
- Let the profile save without a holiday calendar (#106) ([b29da33](https://github.com/igornast/who-is-out-of-office/commit/b29da332334b522a5aae5e2acb7e10226c06285d))
- Give the admin photo upload the same size hint and checks as the profile (#107) ([23a43bd](https://github.com/igornast/who-is-out-of-office/commit/23a43bdc81d193a05069d9b90bd244b778dc3038))
- Open the calendar filter as a bottom sheet on phones (#105) ([0be9844](https://github.com/igornast/who-is-out-of-office/commit/0be9844d7c49093aa726755e934a7de880b230b0))
- Accept profile photos up to 15 MB and explain every rejection (#103) ([621e50f](https://github.com/igornast/who-is-out-of-office/commit/621e50f37c8caca523be7727a772f102b58b59ca))
- Apply weekly digest schedule changes in the running worker (#97) ([2164f9c](https://github.com/igornast/who-is-out-of-office/commit/2164f9c3fcd15d1f58d9e124846764e8e0f57b8c))
- Align Doctrine mapping with migrated schema ([b38b972](https://github.com/igornast/who-is-out-of-office/commit/b38b972d8b42c9c30a77b288f9efb9361706c0fd))
- Guard the dev entrypoint and serve EasyAdmin assets in prod (#64) ([ab1d1ff](https://github.com/igornast/who-is-out-of-office/commit/ab1d1ff1ef3609f2aae493d3bd0bd802a64960d8))


[0.5.0]: https://github.com/igornast/who-is-out-of-office/releases/tag/v0.5.0


## [0.4.0] — 2026-10-30

### Added

- Leave balance ledger ([e501f46](https://github.com/igornast/who-is-out-of-office/commit/e501f46b929408b464243b9cb37baaf85beee1ef))
- Add weekly digest time configuration settings ([37f58f5](https://github.com/igornast/who-is-out-of-office/commit/37f58f5e75ae632822644629d9ba831eb4193252))
- Add auto approve time forecast (#60) ([7762f77](https://github.com/igornast/who-is-out-of-office/commit/7762f77b9bf9ee6a75cbafd56832987544f86ade))

### Fixed

- Stop double leave allowance for new users and correct labels and docs ([1d964fd](https://github.com/igornast/who-is-out-of-office/commit/1d964fd9e2c155703472d8026cb71941f5e49149))
- Production docker configuration and mailer service fixes ([b9ce345](https://github.com/igornast/who-is-out-of-office/commit/b9ce34574f3f11929f1ab0b0af31b5a54a619090))


[0.4.0]: https://github.com/igornast/who-is-out-of-office/releases/tag/v0.4.0


## [0.3.0] — 2026-06-03

### Added

- Extend fixtures ([9573b8c](https://github.com/igornast/who-is-out-of-office/commit/9573b8cba258fc79b02757065b483bf8708bdb8c))
- Add more tests for feed customization ([f2b28dc](https://github.com/igornast/who-is-out-of-office/commit/f2b28dc126c035a1657267ad8a486cc3b593c3c0))
- Improve feed customization modal ([aa72aba](https://github.com/igornast/who-is-out-of-office/commit/aa72aba18eecbccd7e03159925c8174395e66743))
- Improve feed customization modal ([3988b1e](https://github.com/igornast/who-is-out-of-office/commit/3988b1eda1522e20f60225ff32213b29ba8ab22b))
- Improve orgnization chart ([3b77a76](https://github.com/igornast/who-is-out-of-office/commit/3b77a76b7bff0e2c93380ac62e3cd2aee86c3989))
- Feed picker customization and org chart ([34b64b1](https://github.com/igornast/who-is-out-of-office/commit/34b64b1ba16f23ab90cd90ab1a380e428dacaf8b))
- Add public holidays to leave request calendar ([fbf1f84](https://github.com/igornast/who-is-out-of-office/commit/fbf1f84e63e446c8d677bfcca2a3c06136a5c8b6))
- Ical integration customization ([b5fb5d0](https://github.com/igornast/who-is-out-of-office/commit/b5fb5d078a379c7ad2e4f9165b5f0e88190098a5))
- News feed area and homepage link ([09d86e7](https://github.com/igornast/who-is-out-of-office/commit/09d86e7dbfc4fa19ee3aef838b5205522245c491))

### Fixed

- Calendar customization modal checkboxes style ([2ddd19c](https://github.com/igornast/who-is-out-of-office/commit/2ddd19c2473fa7913075e9105e09b90248ac49a6))
- Fix the invitation confirmation flow and related tests ([db87ff5](https://github.com/igornast/who-is-out-of-office/commit/db87ff546322ba3fe9691741c91b050feada0b1c))


[0.3.0]: https://github.com/igornast/who-is-out-of-office/releases/tag/v0.3.0


## [0.2.0] — 2026-04-25

### Added

- Add organization name ([642ce00](https://github.com/igornast/who-is-out-of-office/commit/642ce00b1dda0b2e64696c42c5f5fcea1c98ae43))
- Add 2factor authentication ([b912821](https://github.com/igornast/who-is-out-of-office/commit/b912821639164f4abe29b71e514dabe0e21fb2c8))
- Minor improvements ([325e754](https://github.com/igornast/who-is-out-of-office/commit/325e754c3cb64bf8a9ad49aacbe1e85e2fba0c1e))
- Mark encryptor lazy service ([e10c8ce](https://github.com/igornast/who-is-out-of-office/commit/e10c8ce4e5813c0912a49ae66ba0cc15757f873c))
- Slack-status-sync ([b2b72d1](https://github.com/igornast/who-is-out-of-office/commit/b2b72d16eb55efdb31cd51f6bf0e44d0e57ce94c))
- Leave request types sorting, and request calendar improvements ([def47e9](https://github.com/igornast/who-is-out-of-office/commit/def47e9c9bb86a0e5429fb41a4b7b0dd63e71dcd))

### Fixed

- Allow lax cookie ([8e23c6d](https://github.com/igornast/who-is-out-of-office/commit/8e23c6d719bda55ce27e640a30e2782f27927e94))
- Slack status sync switch ([86b467a](https://github.com/igornast/who-is-out-of-office/commit/86b467ac17894eb5cbb0cf7fb1f4a5297e1aec99))
- Add missing .env placeholders ([7730fec](https://github.com/igornast/who-is-out-of-office/commit/7730fecbfa8ea2b339d14db1ae1d0a6e65ef9bd3))
- Mailpit docker configuration ([73eaf07](https://github.com/igornast/who-is-out-of-office/commit/73eaf07a3ceabecaefd1ee4f3745a7219c7aa3ec))


[0.2.0]: https://github.com/igornast/who-is-out-of-office/releases/tag/v0.2.0

## [0.1.0] — 2026-04-08

The first public release of **Who's Out of Office** — a self-hosted staff leave
planner built with **Symfony 7.4** and **PHP 8.5**. One place to request time
off, see who's around, and keep the whole team in sync — without juggling
spreadsheets or paid SaaS.

### Added

#### Leave management
- End-to-end leave request workflow: **request → approve → reject → withdraw**, with status tracking and audit-friendly history
- **Configurable leave types** so each organization can model its own categories (vacation, sick, parental, etc.)
- **Smart workday calculation** that automatically skips weekends, custom non-working days, and public holidays
- **Auto-approve** for low-friction policies, with a configurable delay before requests are confirmed
- **Annual balance reset** as a scheduled job, so the new year starts clean

#### Team calendar & public holidays
- Full **team calendar view** showing absences at a glance
- **Public holiday calendars** powered by the Date Nager API — import any country with one command
- **Regional subdivision support** (e.g. `DE-BY`, `ES-CT`) so users only see holidays that actually apply to them
- **iCal subscription feed** per user — plug Who's Out of Office into Google Calendar, Apple Calendar, or Outlook

#### Slack integration
- **In-Slack approvals**: managers approve or reject requests directly from a Slack message — no context switch
- **Weekly digest** posted every Monday morning: who's out, upcoming birthdays, work anniversaries, and public holidays for the week
- **Private DMs** to requesters when their leave is approved, rejected, or auto-approved
- **Signed webhook endpoint** with full Slack signing-secret verification

#### Email notifications
- **Async transactional emails** via Symfony Messenger for pending, approved, rejected, and withdrawn requests
- **Token-based invitation emails** for onboarding new team members
- Per-user toggle to opt out of email notifications

#### Dashboard & user experience
- A redesigned **dashboard** with at-a-glance widgets: who's out today, upcoming absences, birthdays, work anniversaries, and team overview
- **Warm Teal design system** — a custom EasyAdmin theme with a polished light **and** dark mode
- **Symfony UX-powered leave request form** with an improved date picker and live workday calculation
- **User profiles** with avatar upload, working-days configuration, contract start date, and Slack member ID
- **Birthday & work anniversary celebrations** surfaced both on the dashboard and in the Slack digest
- Localized error pages that match the application theme

#### Admin & settings
- **EasyAdmin-based admin panel** for users, leave requests, leave types, and public holidays
- **YAML-based application settings** module with a dedicated admin area — change behavior without touching code
- **User invitation system** so admins can onboard team members without sharing passwords

### Security
- **Role-based access control** with distinct Admin, Manager, and Employee permissions
- **CSRF protection** using Symfony 7.4's stateless double-submit cookie pattern
- **Hash-verified iCal feeds** — calendar URLs are unguessable per user
- **Slack webhook signature verification** on every interactive request
- **Session lifetime** extended to 7 days for a smoother daily experience

### Developer experience
- **PHP 8.5** with strict types enforced project-wide
- **PHPStan level 8** static analysis
- **85% unit test coverage** with [Pest](https://pestphp.com/)
- **Pest architecture tests** enforcing module isolation, naming conventions, and clean layer dependencies
- **Functional tests** running against a real database, plus end-to-end Panther tests for the critical flows
- **One-command setup** via Docker — `just start` boots the whole stack, runs migrations, and loads dev fixtures
- Continuous integration on GitHub Actions with code coverage reporting via Codecov

### Documentation
- Public **README** with screenshots, quick start, and Slack integration guide
- **CONTRIBUTING.md** and **SECURITY.md**
- Per-module READMEs for the Admin, Settings, and Email modules
- AGPL-3.0 license

[0.1.0]: https://github.com/igornast/who-is-out-of-office/releases/tag/v0.1.0
