# redeemer2
Verwaltung von Mitgliedern, Knoten und Geräten bei FunkFeuer Wien.

Paritätsmatrix zum Legacy-System: [app/docs/paritaet.md](app/docs/paritaet.md)

Lokaler Rewrite-Stack (Symfony unter `/wien/`, PostgreSQL 13, OpenLDAP, Mailpit): `make rewrite-up`, `make rewrite-test`, `make rewrite-down`, siehe [app/docs/teststack.md](app/docs/teststack.md)

Release archive (`redeemer-VERSION.tar.gz` with SHA-256 and commit id): `make rewrite-release VERSION=x.y.z`, `make rewrite-release-smoke VERSION=x.y.z`, see [app/docs/release.md](app/docs/release.md); published as a GitHub release by a `v*` tag on `main` (workflow `.github/workflows/rewrite-release.yml`)

Deployment on a server (one-time setup, `sudo redeemer-deploy install …`, rollback, cutover checklist): see [app/docs/deployment.md](app/docs/deployment.md); demo in the isolated stack: `make rewrite-deploy-demo`
