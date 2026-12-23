import type { RouterConfig } from "@nuxt/schema";
import { dynamicPageRoute } from "#dynamic-ui-app/dynamic-page/route";

// The only page FILES: sign-in, the cPanel home tiles, the user guide and "Your security"
// (QR code and recovery codes need more than a DynamicUI form). Every other
// screen is resolved by the API (App\Pages\PanelPageResolver) through the catch-all.
const pages = import.meta.glob(["./pages/login.vue", "./pages/index.vue", "./pages/guide.vue", "./pages/account/security.vue"]);

export default <RouterConfig>{
  routes: () => {
    // Lazy pages sit behind <Suspense>; a page transition would mount them twice.
    const meta = { pageTransition: false, layoutTransition: false };

    return [
      { name: "login", path: "/login", component: pages["./pages/login.vue"], meta: { ...meta, layout: false, middleware: "panel-guest" } },
      { name: "home", path: "/", component: pages["./pages/index.vue"], meta: { ...meta, layout: "panel", middleware: "panel-auth" } },
      { name: "guide", path: "/guide", component: pages["./pages/guide.vue"], meta: { ...meta, layout: "panel", middleware: "panel-auth" } },
      { name: "account-security", path: "/account/security", component: pages["./pages/account/security.vue"], meta: { ...meta, layout: "panel", middleware: "panel-auth" } },
      // LAST, so the routes above always win.
      dynamicPageRoute({ name: "dynamic", layout: "panel", home: "/", loginPath: "/login", meta: { ...meta, middleware: "panel-auth" } }),
    ];
  },
};
