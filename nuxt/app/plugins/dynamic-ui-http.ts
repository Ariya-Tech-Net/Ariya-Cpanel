import type { DynamicUiHttp } from "@ariyatech/dynamic-ui";

// Every request the dynamic-ui layer makes (pages, rows, forms, actions) goes
// through the panel's client, so it carries the token and the encryption hooks.
export default defineNuxtPlugin(() => {
  const dynamicUiHttp: DynamicUiHttp = (url, o = {}) => {
    const { api } = usePanelAPI(o.contentType ?? "application/json");
    return api(url, { method: o.method, body: o.body, query: o.query, responseType: o.responseType, headers: o.headers });
  };
  return { provide: { dynamicUiHttp } };
});
