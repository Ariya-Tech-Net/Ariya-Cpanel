import { defineStore } from "pinia";
import { extractLaravelErrors } from "@ariyatech/dynamic-ui/utils/extractLaravelErrors";

/** Panel session: token in `panel_token`, profile + nav from check-login-status (§9.6). */
export const usePanelAuth = defineStore("panelAuth", {
  state: () => ({
    admin: null as { id: number; name: string; email: string } | null,
    sidebar: null as { nav?: any[]; home?: string; brandName?: string } | null,
  }),
  actions: {
    /** true = signed in; {two_factor, challenge, methods} = a second step is needed; otherwise field errors. */
    async login(email: string, password: string): Promise<true | { two_factor: true; challenge: string; methods: string[] } | Record<string, string>> {
      try {
        const { api, apis } = usePanelAPI();
        const res: any = await api(apis.login, { method: "POST", body: { email, password } });
        if (res.two_factor) return res;
        useAuthToken("panel_token").value = res.token;
        this.admin = res.admin;
        return true;
      } catch (err: any) {
        return extractLaravelErrors(err);
      }
    },

    /** Second step. No code = ask whether Telegram approved it yet ("pending" until then). */
    async twoFactor(challenge: string, code?: string): Promise<true | "pending" | Record<string, string>> {
      try {
        const { api } = usePanelAPI();
        const res: any = await api.raw("login/two-factor", { method: "POST", body: { challenge, code } });
        if (res.status === 202) return "pending";
        useAuthToken("panel_token").value = res._data.token;
        this.admin = res._data.admin;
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
