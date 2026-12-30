# Security

Please do not open a public issue for a security problem. Report it privately through GitHub: **Security → Report a vulnerability** in this repository.

Include the plugin version, the LibreNMS version, and the steps to reproduce the problem. Please remove real addresses, hostnames and tokens.

Only the latest release receives security fixes.

## What the plugin does and does not do

- It only reads from the Akvorado console.
- Every page, API endpoint and MCP tool checks the LibreNMS device and port permissions of the user.
- The Akvorado token is stored encrypted when you save it in the web interface.
- The MCP server, the metadata feed and reverse DNS lookups are off by default.
