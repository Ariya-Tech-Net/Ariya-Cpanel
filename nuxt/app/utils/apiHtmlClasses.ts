// Classes used in HTML the API sends (ShowField::html). The sanitizer drops `style`,
// so that markup is styled with Tailwind classes, and Tailwind only builds classes it
// finds in app/**: they are listed here so they exist. Keep in step with
// api/app/Services/Uptime.php::chartHtml() and api/app/Repositories/BackupRepository.php.
export const API_HTML_CLASSES = [
  "flex items-end gap-[3px] h-9 flex-1 rounded-sm",
  "bg-emerald-500 bg-lime-500 bg-amber-500 bg-red-500 bg-gray-200 dark:bg-gray-700",
  "mt-1 justify-between text-[11px] text-gray-400",
  "m-0 max-h-80 overflow-auto whitespace-pre-wrap text-xs leading-relaxed",
  "max-h-[32rem] whitespace-pre text-base",
  // Disk usage bars (api/app/Repositories/ToolsRepository.php::diskPage)
  "w-48 shrink-0 h-2.5 rounded-full bg-gray-100 dark:bg-gray-800 bg-blue-500 bg-gray-400 w-20 text-end text-sm tabular-nums gap-3 items-center",
  "w-[5%] w-[10%] w-[15%] w-[20%] w-[25%] w-[30%] w-[35%] w-[40%] w-[45%] w-[50%] w-[55%] w-[60%] w-[65%] w-[70%] w-[75%] w-[80%] w-[85%] w-[90%] w-[95%] w-[100%]",
] as const;
