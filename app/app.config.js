module.exports = ({ config }) => ({
    ...config,
    extra: {
        ...config.extra,
        // Local/dev override so a build can point at a non-default API host
        // (e.g. E2E_API_BASE_URL=http://127.0.0.1:8001/api/v1 npx expo export).
        ...(process.env.E2E_API_BASE_URL ? { apiBaseUrl: process.env.E2E_API_BASE_URL } : {}),
    },
});
