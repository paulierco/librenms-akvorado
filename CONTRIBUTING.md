# Contributing

Bug reports, ideas and test results from other switches are welcome.

## Report a problem

Open an issue and include the plugin, LibreNMS and Akvorado versions, the switch model and its software version. Replace real names and addresses, for example with `192.0.2.10`.

## Change the code

1. Create a branch from `main`.
2. Add a test that fails without your change.
3. Run the tests: see [Development and tests](docs/development.md).
4. Open a pull request. GitHub runs all tests, including those with real LibreNMS and Akvorado.

Please keep these rules:

- Never invent data. If a value is unknown, show that it is unknown and not `0`.
- Every page and endpoint must respect the LibreNMS permissions of the user.
- Queries to Akvorado must have a limit.
- New features that add load or show sensitive data are off by default.
- Tests and screenshots use only documentation addresses (RFC 5737) and `example.net` names.

If you use AI tools, read, run and understand the change before you open the pull request.
