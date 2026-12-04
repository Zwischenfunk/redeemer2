# redeemer2
Verwaltung von Mitgliedern, Knoten und Geräten bei FunkFeuer Wien.

Paritätsmatrix zum Legacy-System: [app/docs/paritaet.md](app/docs/paritaet.md)

Lokaler Rewrite-Stack (Symfony unter `/wien/`, PostgreSQL 13, OpenLDAP, Mailpit): `make rewrite-up`, `make rewrite-test`, `make rewrite-down`, siehe [app/docs/teststack.md](app/docs/teststack.md)

Release-Archiv (`redeemer-VERSION.tar.gz` mit SHA-256 und Commitkennung): `make rewrite-release VERSION=x.y.z`, `make rewrite-release-smoke VERSION=x.y.z`, siehe [app/docs/release.md](app/docs/release.md); Veröffentlichung als GitHub-Release per `v*`-Tag auf `main` (Workflow `.github/workflows/rewrite-release.yml`)
