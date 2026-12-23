// A token is required to enter the panel; the API decides whether it is still valid
// (a 401 anywhere signs the admin out — see usePanelAPI).
export default defineNuxtRouteMiddleware(() => {
  if (!useAuthToken("panel_token").value) return navigateTo("/login");
});
