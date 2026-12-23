export default defineNuxtRouteMiddleware(() => {
  if (useAuthToken("panel_token").value) return navigateTo("/");
});
