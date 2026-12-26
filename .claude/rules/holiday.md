---
paths:
  - "app/src/Module/Holiday/**"
  - "app/src/Infrastructure/DataNager/**"
  - "app/tests/**/Holiday/**"
---

# Holiday rules

## Holiday Module
- Public holiday calendar management
- Integration with Date Nager API for importing holidays
- Country-specific holiday calendars with regional subdivision support
- Holidays store `isGlobal` flag and `counties` (JSON array of subdivision codes like `DE-BY`)
- Users can set a `subdivisionCode` to filter holidays to their region
- Workday calculation, new-request date picker, weekly Slack digest and Slack holiday status apply `isGlobal` (national) holidays to every user on the calendar and regional holidays only when the user's `subdivisionCode` is in `counties`, so users without a region get national holidays only
- Calendar re-import (`SyncCalendarCommandHandler` + `HolidayImportReconciler`) updates holidays in place and keeps their ids, because `slack_holiday_status` references them
- Syncs and imports accept only `HolidayFacadeInterface::getSyncableYears()` (the current and next year). `SyncCalendarCommandHandler` throws `HolidaySyncYearNotAllowedException` for any other year, so the list page, the import page and `app:holiday:import` share the rule
- A sync of year N stores only the Nager entries dated in year N. Feeds can list an observed day off under the neighbouring year (for example, the US 2028 feed lists New Year's Day on 2027-12-31). `SyncCalendarCommandHandler` drops such entries and logs them at info (`[HOLIDAY][SYNC]`). That day is not stored (accepted limitation). This keeps repeat syncs free of duplicates and holiday ids stable, because each year's sync only touches rows dated in that year
