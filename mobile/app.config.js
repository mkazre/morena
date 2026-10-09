// Extends app.json. MORENA_API_URL lets a test build point at another server (e.g. http://localhost:8000);
// store builds always use the live server from app.json.
module.exports = ({ config }) => ({
  ...config,
  extra: { ...config.extra, apiUrl: process.env.MORENA_API_URL || config.extra.apiUrl },
});
