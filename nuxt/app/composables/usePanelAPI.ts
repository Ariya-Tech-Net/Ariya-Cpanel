import { ofetch } from "ofetch";
import { startApiLoad, endApiLoad } from "@ariyatech/dynamic-ui/utils/loadingBar";

/**
 * The panel's HTTP client: base `<API>/api/admin`, the bearer token from
 * `panel_token`, and dynamic-ui's payload-encryption hooks (inert with no key).
 */
export const usePanelAPI = (contentType: string = "application/json") => {
  const apis = {
    login: "login",
    logout: "auth/logout",
    session: "auth/check-login-status",
    home: "home",
    serverStatus: "server-status",
    update: "update",
  };

  const raw = defineApi(contentType);
  const api = Object.assign(dedupeGet(raw), { raw: raw.raw });
  return { api, apis };
};

// A lazy page can mount twice behind <Suspense>; collapse identical in-flight GETs.
const inflight = new Map<string, Promise<any>>();
function dedupeGet(raw: (url: string, opts?: any) => Promise<any>) {
  return (url: string, opts: Record<string, any> = {}) => {
    if (String(opts.method ?? "GET").toUpperCase() !== "GET") return raw(url, opts);
    const key = `${url}::${JSON.stringify(opts.query ?? {})}`;
    if (inflight.has(key)) return inflight.get(key)!;
    const p = raw(url, opts);
    inflight.set(key, p);
    p.then(() => inflight.delete(key), () => inflight.delete(key));
    return p;
  };
}

function defineApi(contentType: string) {
  const base = String(useRuntimeConfig().public.apiBase ?? "").replace(/\/+$/, "");
  // Read in a valid Nuxt context; the hooks below use the live refs.
  const tokenRef = useAuthToken("panel_token");
  const encryption = useEncryptionHooks();
  const nuxtApp = useNuxtApp();

  return ofetch.create({
    baseURL: `${base}/api/admin`,
    headers: {
      Accept: "application/json",
      ...(contentType !== "multipart/form-data" && { "Content-Type": contentType }),
    },
    // Encryption LAST, so it seals the token set just before it (dynamic-ui §17).
    onRequest: [
      ({ options }) => {
        startApiLoad();
        if (!options.headers) options.headers = new Headers();
        options.headers.set("accept-language", "en");
        if (tokenRef.value) options.headers.set("Authorization", `Bearer ${tokenRef.value}`);
      },
      encryption.onRequest,
    ],
    onResponse: [encryption.onResponse, () => endApiLoad()],
    onRequestError() {
      endApiLoad();
    },
    onResponseError({ response }) {
      if (response.status !== 401) return;
      // Drop the dead token first, or the guest middleware bounces /login back to /.
      tokenRef.value = null;
      void nuxtApp.runWithContext(() => {
        usePanelAuth().$patch({ admin: null, sidebar: null });
        clearNuxtData("panel-session");
        return navigateTo("/login");
      });
    },
  });
}
