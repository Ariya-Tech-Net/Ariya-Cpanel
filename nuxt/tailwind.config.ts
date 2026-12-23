import type { Config } from "tailwindcss";

// The primary scale, safelist, dark mode and RTL plugin come from the dynamic-ui
// layer's tailwind.config (deep-merged). This only adds the app's own files.
export default <Config>{
  content: ["./app/**/*.{vue,ts,js}"],
  plugins: [],
};
