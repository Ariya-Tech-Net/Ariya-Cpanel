// Ariya Panel — the cPanel-style front end for a single Linux server.
//
// One portal on BASE_DOMAIN. Apart from the sign-in page and the home tiles, every
// screen is described by the API (GET /api/admin/dynamic-page) and rendered by the
// dynamic-ui layer's catch-all route (§10) — a new screen is a backend change.

const bareHost = (value: string | undefined, fallback: string) =>
  (value || fallback).replace(/^https?:\/\//, "").replace(/[:/].*$/, "");
const SITE_HOST = bareHost(process.env.NUXT_PUBLIC_SITE_URL, "cpanel.test");
const API_BASE = (process.env.NUXT_PUBLIC_API_BASE || "").replace(/\/+$/, "");

export default defineNuxtConfig({
  extends: ["@ariyatech/dynamic-ui/nuxt"],
  compatibilityDate: "2025-04-03",
  devtools: { enabled: false },

  modules: ["@pinia/nuxt", "@nuxtjs/i18n"],
  css: ["~/assets/css/app.css"],

  app: {
    head: {
      title: "Ariya Panel",
      link: [{ rel: "icon", type: "image/svg+xml", href: "/favicon.svg" }],
      meta: [{ name: "viewport", content: "width=device-width, initial-scale=1" }, { name: "robots", content: "noindex" }],
    },
  },

  runtimeConfig: {
    public: {
      appName: process.env.NUXT_PUBLIC_APP_NAME || "Ariya Panel",
      // The API root; the panel's client adds /api/admin.
      apiBase: API_BASE,
      siteHost: SITE_HOST,
      dynamicUi: {
        apiBase: process.env.NUXT_PUBLIC_DYNAMIC_UI_API_BASE || API_BASE,
        // RELATIVE: resolved against the panel client's base (<API>/api/admin), so it
        // reaches the authenticated resolver, not the package's public one.
        pageResolveUrl: process.env.NUXT_PUBLIC_DYNAMIC_UI_PAGE_RESOLVE_URL || "dynamic-page",
        // ABSOLUTE: the public brand endpoint (name, colours, server-status card).
        platformUrl: process.env.NUXT_PUBLIC_DYNAMIC_UI_PLATFORM_URL || (API_BASE ? `${API_BASE}/api/platform` : ""),
        defaultTheme: process.env.NUXT_PUBLIC_DYNAMIC_UI_DEFAULT_THEME ?? "panel",
        // The whole panel is behind a sign-in: with an encryption key set it renders
        // in the browser only (§17.6), because the server can no longer see the token.
        clientOnlyHosts: [SITE_HOST],
      },
    },
  },

  nitro: { output: { dir: process.env.NITRO_OUTPUT_DIR || ".output" } },
  sourcemap: { server: false, client: false },
  typescript: { typeCheck: false, strict: false },

  vite: {
    server: { allowedHosts: [SITE_HOST, "localhost"] },
    optimizeDeps: { include: ["lucide-vue-next", "pinia"] },
  },

  i18n: {
    strategy: "no_prefix",
    defaultLocale: "en",
    detectBrowserLanguage: false,
    langDir: "locales",
    locales: [{ code: "en", name: "English", file: "en.json" }],
  },
});
