// pm2 process for the panel front end, behind nginx on ${BASE_DOMAIN}.
// Named "<Name>:<port>" like the other apps on the server, e.g. AriyaCpanel:3120.
// deploy.sh passes PANEL_PM2_NAME and NUXT_PORT from server/panel.env.
const port = Number(process.env.NUXT_PORT || 3120);

module.exports = {
  apps: [{
    name: `${process.env.PANEL_PM2_NAME || "AriyaCpanel"}:${port}`,
    cwd: __dirname,
    script: ".output/server/index.mjs",
    env: { NODE_ENV: "production", PORT: port, HOST: "127.0.0.1" },
    max_memory_restart: "400M",
  }],
};
