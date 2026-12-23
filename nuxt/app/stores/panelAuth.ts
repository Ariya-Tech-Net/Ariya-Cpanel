import { defineStore } from "pinia";
import { extractLaravelErrors } from "@ariyatech/dynamic-ui/utils/extractLaravelErrors";

/** Panel session: token in `panel_token`, profile + nav from check-login-status (§9.6). */
export const usePanelAuth = defineStore("panelAuth", {
  state: () => ({
    admin: null as { id: number; name: string; email: string } | null,
    sidebar: null as { nav?: any[]; home?: string; brandName?: string } | null,
  }),
  actions: {
    async login(email: string, password: string): Promise<true | Record<string, string>> {
      try {
        const { api, apis } = usePanelAPI();
        const res: any = await api(apis.login, { method: "POST", body: { email, password } });
        useAuthToken("panel_token").value = res.token;
        this.admin = res.admin;
        return true;
      } catch (err: any) {
        return extractLaravelErrors(err);
      }
    },

    async logout() {
      try {
        const { api, apis } = usePanelAPI();
        await api(apis.logout, { method: "POST" });
      } catch {
        // Clear the local session regardless.
      }
      useAuthToken("panel_token").value = null;
      this.admin = null;
      this.sidebar = null;
      clearNuxtData("panel-session");
    },

    async fetchSession() {
      const { api, apis } = usePanelAPI();
      const res: any = await api(apis.session);
      this.admin = res.admin;
      this.sidebar = res.sidebar;
      return res;
    },
  },
});
