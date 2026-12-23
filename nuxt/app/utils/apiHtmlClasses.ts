// Classes used in HTML the API sends (ShowField::html). The sanitizer drops `style`,
// so that markup is styled with Tailwind classes, and Tailwind only builds classes it
// finds in app/**: they are listed here so they exist. Keep in step with
// api/app/Services/Uptime.php::chartHtml() and api/app/Repositories/BackupRepository.php.
export const API_HTML_CLASSES = [
  "flex items-end gap-[3px] h-9 flex-1 rounded-sm",
  "bg-emerald-500 bg-lime-500 bg-amber-500 bg-red-500 bg-gray-200 dark:bg-gray-700",
  "mt-1 justify-between text-[11px] text-gray-400",
  "m-0 max-h-80 overflow-auto whitespace-pre-wrap text-xs leading-relaxed",
] as const;
