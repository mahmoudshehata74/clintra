import js from '@eslint/js'
import globals from 'globals'
import reactHooks from 'eslint-plugin-react-hooks'
import reactRefresh from 'eslint-plugin-react-refresh'
import tseslint from 'typescript-eslint'
import { defineConfig, globalIgnores } from 'eslint/config'

// START-5: the clinic's day ends at 06:00 Cairo. Code takes a date from the clock only through domain/time.ts:
// clinicDay() for the clinic's own day (visits, the day screen, money, reports), calendarDayInCairo() for what is
// really calendar (local/build/clinic-day-uses.md). Anything else here fails the lint.
const CLOCK_DATE_MESSAGE =
  "Take a date from the clock only through domain/time.ts: clinicDay() for the clinic's day, calendarDayInCairo() where the calendar is meant (START-5).";
const clockDateSelectors = [
  {
    // The device's own time zone, never Cairo's.
    selector: "CallExpression[callee.property.name=/^(getDate|getDay|getHours|getMonth|getFullYear|toLocaleDateString|toLocaleTimeString|toDateString)$/]",
    message: CLOCK_DATE_MESSAGE,
  },
  {
    // UTC's date, never Cairo's.
    selector: "CallExpression[callee.property.name=/^(slice|substring|substr)$/][callee.object.callee.property.name='toISOString']",
    message: CLOCK_DATE_MESSAGE,
  },
]
const intlDateSelector = { selector: "NewExpression[callee.object.name='Intl'][callee.property.name='DateTimeFormat']", message: CLOCK_DATE_MESSAGE }
// Files that format a Cairo date or time themselves: time.ts and the display formatters of a given day or instant.
const INTL_DATE_FILES = [
  'src/domain/time.ts',
  'src/domain/displayDate.ts',
  'src/components/appBarDate.ts',
  // A real date and time shown as it is (calendar).
  'src/auth/EnforcementNotice.tsx',
  'src/screens/day/IdentityRolloutPanel.tsx',
  'src/screens/day/StaffIdentityActions.tsx',
  'src/sync/codeNotices.ts',
  // The month of the platform's review cap (calendar, as the API's ReviewController).
  'src/visitReview/reviewTransport.ts',
]
// Files that mean the calendar day, each for its reason in local/build/clinic-day-uses.md.
const CALENDAR_DAY_FILES = [
  'src/domain/time.ts',
  'src/domain/displayDate.ts',
  // Dates a person picks: a follow-up's due date, an attachment's "taken on".
  'src/domain/followUps.ts',
  'src/screens/followUps/followUpsModel.ts',
  'src/screens/followUps/FollowUpsScreen.tsx',
  'src/screens/patient/profileModel.ts',
  'src/screens/messages/suggestedMessages.ts',
  'src/db/attachments.ts',
  'src/screens/patient/AttachmentsPanel.tsx',
  // Printed or shown real dates and times.
  'src/screens/day/InvoiceSheet.tsx',
  'src/screens/day/printedAt.ts',
  'src/screens/prescription/printModel.ts',
  'src/screens/reports/ReportsScreen.tsx',
  'src/screens/visit/correctionModel.ts',
  'src/sync/supportSessions.ts',
  // A visit after midnight is written with its real date (START-5, decision 5).
  'src/screens/messages/messagesModel.ts',
  // Age from a birth year.
  'src/screens/visit/VisitWorkspace.tsx',
  // The first audit pull's window, as the API's DeviceAuditPuller.
  'src/sync/auditSync.ts',
  'src/sync/fakeTransport.ts',
]
const calendarImport = {
  patterns: [{ group: ['**/domain/time', './time'], importNames: ['calendarDayInCairo'], message: CLOCK_DATE_MESSAGE }],
}

export default defineConfig([
  globalIgnores(['dist']),
  {
    files: ['**/*.{ts,tsx}'],
    extends: [
      js.configs.recommended,
      tseslint.configs.recommended,
      reactHooks.configs.flat.recommended,
      reactRefresh.configs.vite,
    ],
    languageOptions: {
      globals: globals.browser,
    },
  },
  {
    // Playwright specs and config run under Node and drive a browser: they
    // need both global sets, and they legitimately export helpers, so the
    // Vite fast-refresh "only export components" rule does not apply here.
    files: ['e2e/**/*.ts', 'playwright.config.ts'],
    languageOptions: {
      globals: { ...globals.node, ...globals.browser },
    },
    rules: {
      'react-refresh/only-export-components': 'off',
    },
  },
  {
    files: ['src/**/*.{ts,tsx}'],
    ignores: ['src/**/*.test.{ts,tsx}'],
    rules: {
      'no-restricted-syntax': ['error', ...clockDateSelectors, intlDateSelector],
      'no-restricted-imports': ['error', calendarImport],
    },
  },
  {
    files: INTL_DATE_FILES,
    rules: { 'no-restricted-syntax': ['error', ...clockDateSelectors] },
  },
  {
    files: CALENDAR_DAY_FILES,
    rules: { 'no-restricted-imports': 'off' },
  },
])
