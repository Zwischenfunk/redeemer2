# Paritätsmatrix: Legacy-Redeemer → Rewrite

Stand: Issue #2 (Work Package W0). Diese Matrix ist die verbindliche
Abnahmegrundlage für #5–#11. Eine Zeile gilt erst als erledigt, wenn ihr
benannter Test grün ist (Issue #10). Zeilen dürfen nicht stillschweigend
entfallen; Abweichungen stehen ausschließlich in Abschnitt 7.

## 1. Quellen und Methode

Referenz ist der Legacy-Stand `2cb614b` des PHP-Redeemers (Front Controller
`index.php`, Smarty-Templates `index.tpl`/`admin.tpl`/`error.tpl`, die Klassen
für Datenbank, Formulare, Tabellen, LDAP und Rechte, `verifymail.php`, die
Skripte unter `js/`, die HTTP-Suite `tests/e2e/test-local-web.py` und der
PostgreSQL-Schema-Dump). Gegengeprüft wurden:

| Quelle | Geprüft auf |
|---|---|
| Menü (`index.tpl`) | Hauptseite, Benutzerdaten, Nodes, VoIP (extern), MeetMe (auskommentiert), Phonebook (extern), Logout |
| Admin-Leiste (`admin.tpl`) | Benutzer anlegen, User-ID ändern, Suche, Impersonation-Anzeige |
| Section-/Action-Dispatch (`index.tpl`, `index.php`) | `member`, `nodes`, `devices`, `ip6`, `v642`, `pwdreset`, `voip`, `voip_sip`, `meetme`, `phonebook` |
| JavaScript | Formularvalidierung, GPS-Umrechnung, Lösch-/Rückgabe-/Ablehnungsdialoge, Mailboxprüfung per POST, Hilfetabellen |
| Mail-Links und Mails | Passwort-Reset-Mail, Zugangsdaten-Mail, `mailto:`-Links nach Übergabevorschlag |
| HTTP-Suite | Fixtures (`testadmin`, `testuser`) und geprüfte Abläufe |
| Schema | Funktionen (`insert*`, `update*`, `delete*`, `member_login`, `update_lastseen`), Constraints, Trigger, Views |

Der Legacy-Code, Dumps und Betriebsdaten werden hier bewusst nicht
übernommen; die Matrix beschreibt nur Verhalten und Verträge.

## 2. Legende

**Status**

| Status | Bedeutung |
|---|---|
| **Pflicht** | Immer sichtbar bzw. ausführbar; Paritätsnachweis zwingend |
| **bedingt** | Nur sichtbar/ausführbar unter genannter Bedingung (Rolle, Objektbezug, Daten); Bedingung ist Teil des Tests |
| **extern** | Link auf ein anderes System; nur Linkziel und Sichtbarkeit sind Vertrag |
| **ausgenommen** | Bewusst nicht Teil des Rewrites (Abschnitt 6) |

**Rollen**: *anon* (nicht angemeldet), *Mitglied* (angemeldet), *Superuser*
(Rolle id 2), *Admin* (Rolle id 1). Rollen werden über den Rollennamen
(`ADMIN_ROLE_NAME`, `SUPERUSER_ROLE_NAME`) und das niedrigste `id_roles` in
`members_roles` bestimmt: 1 = Admin, 2 = Superuser.
*Eigentümer* = `nodes.id_members`, *Tech-C* = `nodes.id_tech_c`;
Gerätebesitz folgt dem Node, IPv6 dem Node bzw. Gerät.

**Schreibweg**: *GET-W* = im Altsystem schreibend per GET (unsicher, im
Rewrite POST+CSRF, siehe A-1). *POST* = schon im Altsystem POST (`do=true`),
im Rewrite zusätzlich CSRF.

**Test column**: concrete PHPUnit tests as `` `ShortClassName::testMethod` ``; stack tests run with PHPUnit
(#3, see [teststack.md](teststack.md)). In 3.3–3.5 the negative tests (foreign object or missing right → denied)
follow the marker `neg:`. A script test (`` `name.test.cjs` ``, Node `--test` in `tests/Js`, run by `make rewrite-js-test`) adds to a PHPUnit
reference, but never replaces it. The guard `tests/Docs/ParityMatrixTest` checks this without the stack
(section 7.6). „Altbestand“ nennt vorhandene Evidenz
in `tests/e2e/test-local-web.py` (Abschnitt 8); sie ersetzt den Rewrite-Test
nicht.

**Folge-Issues**: #5 Login/Session/Rollen/Startseite · #6 Mitglieder,
Rollendelegation, Impersonation, Reset · #7 Nodes, Standort, Tech-C,
Eigentumsübergabe · #8 Mailbox-Status Browser und CLI · #9 Geräte, IPv4,
IPv6, v642 · #10 Paritätsabnahme und Release · #11 Deployment und Rollback.

**ID-Schema**: `PAR-<Bereich>-<Nr>`; Bereiche `AUTH`, `NAV`, `HOME`, `MEM`,
`NODE`, `DEV`, `IP6`, `V642`, `MAIL`, `EXT`, `EXCL`. IDs sind stabil und
werden nie wiederverwendet.

## 3. Hauptmatrix

Alle Alt-URLs sind relativ zur Basis (`BASE`, Standard `/frontend/`;
produktiv vermutlich `/wien/`, siehe Abschnitt 9). Querystrings mit einem der
Zeichen `" ' < > # % { } | ^ ~ [ ] \`` ergeben im Altsystem 400.

### 3.1 Anmeldung, Sitzung, Navigation (#5)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte (SQL / LDAP / Mail) | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-AUTH-01 | `GET /` ohne Sitzung | anon | Login-Formular (Felder `nickname`, `password`, `CSRFtoken`), Cookie `CSRFtoken` (5 min) | – | #5 | `BrowserLoginTest::testLoginFormSetsAFiveMinuteCsrfCookie` |
| PAR-AUTH-02 | `POST /` (`nickname`, `password`, `CSRFtoken`) | anon | Erfolg: 301 auf die angeforderte URI, Header `X-Login-OK: User=<nick>; Id=<id>`, CSRF-Cookie gelöscht, Sitzung angelegt (siehe Abschnitt 4) | LDAP: Suche (genau 1 Treffer, `posixAccount`/`uid`), Bind als Benutzer. SQL: `members` mit `id>0 AND id=uidnumber`, `member_login(lower(nick))` setzt `last_login`, Rollen aus `members_roles` | #5 | `BrowserLoginTest::testBrowserLoginRotatesSessionAndRecordsSuccessfulLogin`, `BrowserLoginTest::testLegacyIndexLoginPreservesRequestedUri` |
| PAR-AUTH-03 | `POST /` mit falschem Passwort | anon | Seite mit „User/Password missmatch“, Header `X-Login-Failed: User/Password error` | LDAP-Bind schlägt fehl; kein `member_login` | #5 | `BrowserLoginTest::testInvalidCredentialsDoNotCreateIdentityOrRecordLogin` |
| PAR-AUTH-04 | `POST /` mit `nickname` und `password`, ohne Cookie/Feld `CSRFtoken` (ohne beide Felder nur das Login-Formular) | anon | 406 | – | #5 | `BrowserLoginTest::testCsrfMustMatchBothTheBrowserAndItsSession`, `BrowserLoginTest::testPostWithoutCredentialsShowsOnlyTheLoginForm` |
| PAR-AUTH-05 | `POST /` mit `nickname`, `password` und abweichendem `CSRFtoken` | anon | 401 | – | #5 | `BrowserLoginTest::testCsrfMustMatchBothTheBrowserAndItsSession` |
| PAR-AUTH-06 | `POST /` mit Nutzer ohne SQL-Mitglied (LDAP-UID ≠ `members.id`) | anon | Anmeldung abgelehnt wie PAR-AUTH-03 | LDAP-Bind erfolgt, SQL-Abgleich schlägt fehl | #5 | `BrowserLoginTest::testInvalidCredentialsDoNotCreateIdentityOrRecordLogin`, `BrowserLoginTest::testMultipleLdapMatchesAreRejected` |
| PAR-AUTH-07 | `GET /?logoff=true` | Mitglied | Sitzung zerstört, Redirect auf Login | – | #5 | `BrowserLoginTest::testOnlyPostWithCsrfLogsOut`, `WriteProtectionTest::testLegacyGetOfPostOnlyEndpointsIsRejected` |
| PAR-AUTH-08 | Sitzungs-Cookie | alle | `SameSite=Strict`, `Secure` (abschaltbar über Konfiguration); Sitzung wird verworfen, wenn die gespeicherte URI nicht zur Basis passt | – | #5 | `KernelConfigTest::testSessionCookieIsConfiguredFromEnvironment`, `BrowserLoginTest::testBrowserLoginRotatesSessionAndRecordsSuccessfulLogin`, `BrowserLoginTest::testAdminWinsOverSuperuserAndRoleRevocationInvalidatesSession` |
| PAR-AUTH-09 | `GET /?section=pwdreset` | anon | Formular: Nickname, falls nicht vorbelegt E-Mail statt Nickname; CSRF-Token | – | #6 | `PasswordResetTest::testFormOffersEmailOrPrefilledNickname` |
| PAR-AUTH-10 | `POST /?section=pwdreset&action=reset` | anon; Treffer über Nickname oder `lower(email)`, `id>0` | Erfolg: „Password was reset. Check your mail …“. Mehr als ein Treffer oder keiner: Fehlermeldung ohne Änderung | LDAP: Passwort per Service-Konto (Filter `uidNumber`) neu gesetzt. Mail an Mitglied: „This is your new password:“ plus Portal-URL. Der Schalter `MEMBER_SUBSCRIBE_MAIL` betrifft diese Mail nicht | #6 | `PasswordResetTest::testResetByEmailChangesLdapPasswordAndMailsIt`, `PasswordResetTest::testResetByNickname`, `PasswordResetTest::testNoMatchChangesNothing`, `PasswordResetTest::testMissingOrWrongTokenIsRefusedWithoutChange` |
| PAR-AUTH-11 | Reset mit mehrdeutigem Treffer | anon | Fehler, kein LDAP-Schreibzugriff, keine Mail | – | #6 | `PasswordResetTest::testAmbiguousEmailChangesNothing` |
| PAR-NAV-01 | Menü „Hauptseite“ `GET /` | Mitglied | Startseite (HOME-*) | – | #5 | `NavigationTest::testMenuEntryOpensItsPage` |
| PAR-NAV-02 | Menü „Benutzerdaten“ `GET ?section=member&action=update` | Mitglied | Eigenes Profil (MEM-04) | – | #5 | `NavigationTest::testMenuEntryOpensItsPage` |
| PAR-NAV-03 | Menü „Nodes“ `GET ?section=nodes` | Mitglied | Node-Übersicht (NODE-01) | – | #5 | `NavigationTest::testMenuEntryOpensItsPage` |
| PAR-NAV-04 | Menü VoIP / Phonebook | Mitglied | Externe Links, siehe EXT-01/EXT-02 | – | #5 | `NavigationTest::testVoipAndPhonebookAreUnchangedExternalLinks` |
| PAR-NAV-05 | Menü „Logout“ | Mitglied | `GET ?logoff=true`, siehe PAR-AUTH-07 | – | #5 | `NavigationTest::testLogoutIsAPostFormInTheMenu` |
| PAR-NAV-06 | Admin-Leiste | Admin, Superuser | Zusatzleiste sichtbar: „Benutzer anlegen“, „User-ID ändern“, Suchformular; für Mitglieder unsichtbar | – | #5 | `NavigationTest::testAdminBarOnlyForAdminAndSuperuser`, `BrowserLoginTest::testProfileAndNavigationUseMemberAndDatabaseRole` |
| PAR-NAV-07 | Impersonation-Anzeige | Admin im fremden Kontext | Goldener Hintergrund, Nickname rot; Rückweg auf eigene Identität möglich | – | #6 | `ImpersonationTest::testAdminSwitchesToMemberAndSeesThatIdentityVisibly`, `ImpersonationTest::testReturnToOriginalIdentity` |
| PAR-NAV-08 | Fußzeile | angemeldet | Zeigt Typ der Client-Adresse (IPv4/IPv6) | – | #5 | `NavigationTest::testFooterShowsTheAddressFamily` |

### 3.2 Startseite (#5)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-HOME-01 | `GET /` | Mitglied | Mitgliedschaftsstatus aus Rollen 3 ordentlich, 4 außerordentlich, 5 kein, 6 fördernd, 7 Ehren; ohne Rolle „unbestimmt“ plus Link auf das Antragsformular | – | #5 | `HomePageTest::testStatusAndCountsFollowTheRoles`, `HomePageTest::testMemberWithoutRoleSeesTheApplicationForm` |
| PAR-HOME-02 | `GET /` | Rollen 3, 4, 7 (**bedingt**) | Zählung der Vereinsmitglieder sichtbar; sonst nicht. Die Altlogik wertet das niedrigste Rollenlabel aus (Mischfälle wie 3+5 oder 3+6 zeigen sie nicht); der Paritätstest legt das tatsächliche Verhalten fest | – | #5 | `HomePageTest::testStatusAndCountsFollowTheRoles`, `BrowserLoginTest::testDashboardShowsOwnerTechCAndIpStatistics` |
| PAR-HOME-03 | `GET /` | Mitglied | Eigene Daten (Name, Adresse, Telefon, E-Mail) mit Statussymbol der Mailboxprüfung | Browser ruft MAIL-01 auf | #5, #8 | `HomePageTest::testOwnDataWithMailboxStatus`, `MailboxStatusPagesTest::testHomePageShowsTheStatusOfTheOwnAddress` |
| PAR-HOME-04 | `GET /` | Mitglied mit offenen Übergabevorschlägen (**bedingt**) | Hinweis mit Anzahl offener Owner-/Tech-C-Vorschläge an mich | – | #5, #7 | `BrowserLoginTest::testDashboardShowsPendingProposalAndNoNodes`, `NodeHandoverTest::testOwnerHandsNodeOverCompletelyByMailAddress` |
| PAR-HOME-05 | `GET /` | Mitglied mit Nodes | Statistik je Node/Gerät: online, wenn `last_seen` jünger als 4 h (nicht Mitternacht-Platzhalter); Spalte v4 immer, v6 nur wenn IPv6 vorhanden; Prozent grün >60, orange >30, sonst rot; Summenzeile bei mehr als einer Gruppe | – | #5 | `HomePageTest::testOnlineStatisticsUseFourHoursAndColours`, `HomePageTest::testIpv6ColumnsOnlyWithIpv6Addresses` |
| PAR-HOME-06 | `GET /` | Mitglied ohne Nodes | „Du hast noch keine Knoten angelegt.“ | – | #5 | `BrowserLoginTest::testDashboardShowsPendingProposalAndNoNodes`, `NodeCrudTest::testMemberCreatesNodeAsOwnerAndTechContact` |

### 3.3 Mitglieder (#6)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-MEM-01 | `GET ?section=member&action=insert` | Admin, Superuser (**bedingt**) | Formular Neuanlage | – | #6 | `MemberCreateTest::testOnlyAdminAndSuperuserMayCreate`, `MailboxStatusPagesTest::testInsertFormShowsAnEmptyStatusForTheTypedAddress`<br>neg: `MemberCreateTest::testOnlyAdminAndSuperuserMayCreate` |
| PAR-MEM-02 | `POST ?section=member&action=insert` (`do=true`) | Admin, Superuser | Mitglied angelegt, Erfolgsseite | Reihenfolge: LDAP-Add (uidNumber/gidNumber −1; leeres Passwort → 8 Zeichen generiert), SQL `insertmember(lower(nick), …)`, LDAP `uidNumber/gidNumber := members.id`, Mail „Frontend Zugangsdaten“ (Absender `MEMBER_SUBSCRIBE_MAIL_FROM`; abschaltbar mit `MEMBER_SUBSCRIBE_MAIL`) | #6 | `MemberCreateTest::testAdminCreatesMemberInLdapAndDatabaseAndMailsTheCredentials`, `MemberCreateTest::testExplicitPasswordIsUsedAndMailed`, `MemberCreateTest::testCreatedMemberCanSignInAndSeesOwnProfile`<br>neg: `MemberCreateTest::testCreateNeedsCsrfTokenAndRejectsUnknownFields`, `WriteProtectionTest::testEveryWriteNeedsAValidToken` |
| PAR-MEM-03 | wie MEM-02, Zuordnung der LDAP-ID scheitert | Admin | Fehler „LDAP-ID konnte nicht zugeordnet werden“, **keine** Mail | LDAP/SQL-Satz bleibt zurück (Teilzustand, wird im Rewrite explizit gemeldet, A-7) | #6 | `MemberAccountsFailureTest::testCreateWithFailingIdAssignmentIsPartialAndSendsNoMail`<br>neg: `MemberAccountsFailureTest::testCreateWithFailingDirectoryChangesNothing` |
| PAR-MEM-04 | `GET ?section=member&action=update` | Mitglied (eigene Daten) | Formular mit eigenen Daten; Passwortfeld nur für die eigene ID; Namen nur für Admin änderbar | – | #6 | `MemberProfileTest::testMemberSeesOwnProfileAsFormWithoutNamesAndRoles`<br>neg: `MemberProfileTest::testMemberCannotReachOrChangeForeignProfiles` |
| PAR-MEM-05 | `POST ?section=member&action=update` | Mitglied (eigen) | Profil gespeichert | LDAP `update_member` (givenName, sn, mail, userPassword), SQL `updatemember(…)` nur nach LDAP-Erfolg | #6 | `MemberProfileTest::testMemberSavesOwnContactDataInDatabaseAndLdap`, `MemberProfileTest::testMemberChangesOwnPasswordWithConfirmation`<br>neg: `MemberProfileTest::testMemberCannotSmuggleNamesNicknameOrRoles`, `MemberProfileTest::testSaveNeedsValidCsrfToken`, `MemberProfileTest::testMismatchingPasswordConfirmationChangesNothing` |
| PAR-MEM-06 | `GET/POST ?section=member&action=update&id=N` | Admin, beliebiges Mitglied | Vollformular inkl. Namen | wie MEM-05 | #6 | `MemberProfileTest::testAdminEditsForeignProfileIncludingNamesButNotPassword`<br>neg: `MemberProfileTest::testMemberCannotReachOrChangeForeignProfiles`, `MemberProfileTest::testUnknownMemberIsNotFoundForPrivilegedAndDeniedForOthers` |
| PAR-MEM-07 | wie MEM-06 (`mini=true`) | Superuser, fremdes Mitglied (**bedingt**) | Eingeschränktes Formular: nur Telefon, Mobil, E-Mail änderbar | wie MEM-05, nur diese Felder; ein mitgesendetes Passwort wird im Altsystem ebenfalls nach LDAP (`userPassword`) geschrieben (Paritätstest legt fest, ob das nur für die eigene ID gilt) | #6 | `MemberProfileTest::testSuperuserGetsContactFormForForeignProfileAndOnlyThat`<br>neg: `MemberProfileTest::testSuperuserCannotBecomeAdminForSelfOrOthers` |
| PAR-MEM-08 | Rollenfeld im Profil (`USER_ROLES`: `[Label, benötigte Rolle, Rollen-IDs]`) | Mitglied nur selbst; Admin beliebig (**bedingt**) | Checkbox bei einer Rolle, Auswahl bei mehreren; Nicht-Admins nur eigene Rolle; im Impersonationsmodus keine Rollen mit id > 2 | SQL `members_roles` ändern | #6 | `MemberProfileTest::testAdminDelegatesAdminAndSuperuserRoles`, `MemberProfileTest::testMemberRoleGroupsFollowRequiredRoleAndSelfOnly`, `MemberProfileTest::testImpersonatingAdminDoesNotGetRoleGroupsOfTheTarget`<br>neg: `MemberProfileTest::testMemberWithoutRequiredRoleGetsNoDelegatedGroups`, `MemberProfileTest::testSuperuserCannotBecomeAdminForSelfOrOthers` |
| PAR-MEM-09 | Admin „Transform me to X“ (`transform=go`) | Admin, Zielmitglied | Sitzungsidentität wechselt, Redirect auf `?section=nodes`; Rückkehr beim Ziel = Ursprungs-ID | Sitzung: `original_id`/`nn`/`fn` | #6 | `ImpersonationTest::testAdminSwitchesToMemberAndSeesThatIdentityVisibly`, `ImpersonationTest::testReturnToOriginalIdentity`, `ImpersonationTest::testSwitchingBetweenTargetsKeepsTheOriginalIdentity`, `ImpersonationTest::testOnlyAdminsMayTransformAndNothingChangesOtherwise`<br>neg: `ImpersonationTest::testOnlyAdminsMayTransformAndNothingChangesOtherwise`, `ImpersonationTest::testTransformNeedsValidCsrfTokenAndExistingMember` |
| PAR-MEM-10 | „User-ID ändern“ (JS-Prompt) → `GET ?section=member&action=update&id=N` | Admin, Superuser | Springt auf Profil der ID | – | #6 | `NavigationTest::testUserIdFormOpensTheProfileOfTheId`<br>neg: `MemberProfileTest::testMemberCannotReachOrChangeForeignProfiles` |
| PAR-MEM-11 | `GET ?section=member&action=delete&id=N` (GET-W) | Admin; Server verweigert bei Rollen 1–8 sowie bei eigenen/Tech-C-Nodes | Mitglied gelöscht | LDAP `delete_member`, danach SQL `deletemember` (löscht `members_roles`-Zeilen, dann `members`) | #6 | `MemberDeleteTest::testAdminDeletesMemberWithoutStateFromLdapAndDatabase`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `MemberDeleteTest::testOnlyAdminsMayDeleteAndTheTokenIsChecked`, `MemberDeleteTest::testOwnAccountAndImpersonatedAccountCannotBeDeleted` |
| PAR-MEM-12 | wie MEM-11 mit Rolle 1–8 oder Node-Bezug | Admin | Abgelehnt mit Meldung, nichts gelöscht | – | #6 | `MemberDeleteTest::testDeleteIsRefusedWhileMembershipOrNodesRemain`, `MemberDeleteTest::testMemberWithNodesButNoRoleIsRefused`<br>neg: `MemberDeleteTest::testOnlyAdminsMayDeleteAndTheTokenIsChecked` |
| PAR-MEM-13 | `POST ?section=member&action=search` (`search`, `ingroups`, `offgroups`, `limitresult`) | Admin, Superuser | 301 auf dieselbe URI (Suchparameter in der Sitzung); Treffer ab 3 Zeichen, numerischer ID oder Gruppenfilter | – | #6 | `MemberSearchTest::testSearchRedirectsToSameUriAndListsMatchesFromTheSession`, `MemberSearchTest::testTooShortSearchStringIsReportedAndNumbersAndGroupsAreAllowed`<br>neg: `MemberSearchTest::testSearchIsOnlyForAdminAndSuperuserAndNeedsCsrf` |
| PAR-MEM-14 | `GET ?section=member&action=search` | Admin, Superuser | Ergebnisliste; Limit 30 (`MAX_LIMITED`) bzw. 150 ohne Limit (`MAX_NOLIMIT`); Spalten u. a. Status, Admin-/Löschmarken, `#Nodes/#TechC`, geändert/letzter Login/angelegt; Admin-Suche trifft zusätzliche Spalten (u. a. Straße), Superuser-Suche nicht | – | #6 | `MemberSearchTest::testListIsLimitedTo30UnlessLimitIsOff`, `MemberSearchTest::testListShowsMembershipStateNodeCountsAndTimestamps`, `MemberSearchTest::testAdminSearchAlsoMatchesStreetSuperuserDoesNot`<br>neg: `MemberSearchTest::testSearchIsOnlyForAdminAndSuperuserAndNeedsCsrf` |
| PAR-MEM-15 | Löschsymbol in Suchliste | nur Admin, ohne Nodes/Tech-C, Status leer oder 5, id ≥ 2 (**bedingt**) | Symbol sichtbar nur unter diesen Bedingungen (reine UI-Bedingung; `id ≥ 2` wird nur hier geprüft, und bei Status 5 zeigt das UI das Symbol, obwohl der Server wegen Rolle 5 verweigert, siehe MEM-11/MEM-12) | – | #6 | `MemberSearchTest::testDeleteIconOnlyForAdminWithoutNodesAndMembershipState`<br>neg: `MemberSearchTest::testSearchIsOnlyForAdminAndSuperuserAndNeedsCsrf` |
| PAR-MEM-16 | Gruppenfilter (`ingroups`/`offgroups`) | Admin, Superuser | Kommagetrennte Rollen-IDs filtern ein bzw. aus | – | #6 | `MemberSearchTest::testGroupFilters`<br>neg: `MemberSearchTest::testInvalidGroupListIsRejectedAndNeverReachesTheSessionOrSql` |
| PAR-MEM-17 | Clientvalidierung (`verifyForm`, `isValidEmail`) | Formulare | Nickname, Namen ≤ 25, Straße ≤ 100, Hausnummer, PLZ, Ort, Telefon/Mobil/Fax, E-Mail ≤ 50, Homepage `https?://`; Servervalidierung muss dieselben Regeln durchsetzen | – | #6 | `MemberProfileTest::testInvalidValuesAreRejectedWithoutAnyChange`, `MemberCreateTest::testInvalidInputChangesNothing`, `MemberProfileTest::testAdminNamesAreValidated`<br>neg: `MemberProfileTest::testMemberCannotSmuggleNamesNicknameOrRoles` |
| PAR-MEM-18 | Zugriff auf fremdes Profil ohne Recht | Mitglied | Verweigert, keine Änderung; Superuser-Sonderfall: Fehlschlag der Mitgliedsprüfung wird still ignoriert (siehe U-2) | – | #6 | `MemberProfileTest::testMemberCannotReachOrChangeForeignProfiles`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied`<br>neg: `MemberProfileTest::testMemberCannotReachOrChangeForeignProfiles`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |

### 3.4 Nodes (#7)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-NODE-01 | `GET ?section=nodes` (optional `id_members`) | Mitglied; `id_members` nur mit Recht | Meine Nodes: Name (Link auf Update), Tech-C mit Rückgabe-/Vorschlagslink, Position (Dezimalgrad aus DMS), Kartenkennzeichen, Link auf Geräte, Löschsymbol nur bei 0 Geräten/IPv6, Vorschlagen oder ausstehend (Ablehnen), Node-ID dezimal/hex | – | #7 | `NodeOverviewTest::testOwnerSeesOwnNodesWithLocationTechContactDevicesAndIds`, `NodeOverviewTest::testEmptyNodeCanBeDeletedAndOnlineStateFollowsLastSeen`<br>neg: `NodeOverviewTest::testOnlyTheOwnListIsShown`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| PAR-NODE-02 | `GET ?section=nodes` | Tech-C eines fremden Nodes (**bedingt**) | Abschnitt „Nodes, bei denen ich Tech-C bin“ mit Rückgabe | – | #7 | `NodeOverviewTest::testTechContactSeesForeignNodesWithOwnerAndResign`<br>neg: `NodeOverviewTest::testOnlyTheOwnListIsShown` |
| PAR-NODE-03 | `GET ?section=nodes` | Empfänger eines Tech-C-Vorschlags (**bedingt**) | Abschnitt mit Annehmen/Ablehnen | – | #7 | `NodeOverviewTest::testInvitedTechContactSeesTheProposalWithAcceptAndDecline`<br>neg: `NodeHandoverTest::testOnlyTheAddressedMemberAcceptsOrDeclines` |
| PAR-NODE-04 | `GET ?section=nodes` | Empfänger eines Owner-Vorschlags (**bedingt**) | Abschnitt mit Annehmen/Ablehnen | – | #7 | `NodeOverviewTest::testProposedOwnerSeesTheProposalWithAcceptAndDecline`<br>neg: `NodeHandoverTest::testOnlyTheAddressedMemberAcceptsOrDeclines` |
| PAR-NODE-05 | `GET ?section=nodes&action=insert` | Mitglied | Formular: Name, GPS (Grad/Minuten/Sekunden), Karte; JS wandelt Dezimal ↔ DMS | – | #7 | `NodeCrudTest::testInsertFormOffersNameCoordinatesDecimalHelpersAndMap`<br>neg: `WriteProtectionTest::testEveryWriteNeedsAValidToken` |
| PAR-NODE-06 | `POST ?section=nodes&action=insert` (`do=true`) | Mitglied (wird Eigentümer und Tech-C) | Node angelegt; Name `[a-z0-9]([a-z0-9-]{0,23}[a-z0-9])?`, gültiger Domainname `<name>.wien.funkfeuer.at`, eindeutig ohne Groß/Klein | SQL `insertnode` (Eigentümer = Tech-C) | #7 | `NodeCrudTest::testMemberCreatesNodeAsOwnerAndTechContact`, `NodeCrudTest::testNodeWithoutCoordinatesAndMapKeepsTheNameAsEntered`, `NodeCrudTest::testInvalidNodeIsRejectedWithTheFormAndNothingIsWritten`<br>neg: `NodeCrudTest::testWritesNeedPostAndAValidToken`, `WriteProtectionTest::testEveryWriteNeedsAValidToken` |
| PAR-NODE-07 | `GET/POST ?section=nodes&action=update&id=N` | Eigentümer oder Tech-C (kein Admin-Sonderrecht) | Formular bzw. Speichern von Name, Koordinaten, Karte | SQL `updatenode` | #7 | `NodeCrudTest::testOwnerAndTechContactChangeNameLocationAndMap`, `NodeCrudTest::testChangeIsRejectedForInvalidOrTakenNames`<br>neg: `NodeCrudTest::testChangeIsRefusedForUninvolvedMembersRecipientsAndAdmins`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| PAR-NODE-08 | `GET ?section=nodes&action=delete&id=N` (GET-W) | Eigentümer oder Tech-C; Node ohne Geräte/IPv6 | Node gelöscht samt Vorschlagszeile | SQL `deletenode` + Löschung der Vorschlagszeile (negierte ID) | #7 | `NodeCrudTest::testDeleteAsksFirstAndThenRemovesTheNodeWithItsProposal`, `NodeCrudTest::testTechContactMayDeleteAnEmptyNode`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeCrudTest::testDeleteIsRefusedForUninvolvedMembersRecipientsAndAdmins`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| PAR-NODE-09 | wie NODE-08 mit Geräten oder IPv6 | Eigentümer | Kein Löschsymbol; direkter Aufruf wird abgelehnt (FK `RESTRICT`) | – | #7 | `NodeCrudTest::testDeleteIsRefusedWhileDevicesOrAddressesHangOnTheNode`, `NodeWriteTest::testNodeWithOnlyAnIpv6AddressIsNotDeletable`<br>neg: `NodeCrudTest::testDeleteIsRefusedForUninvolvedMembersRecipientsAndAdmins` |
| PAR-NODE-10 | `GET/POST ?section=nodes&action=proposeOwner&id=N` (Feld `id_tech_c` = ID, E-Mail oder Nickname; Checkbox `stay_tech_c`, Standard an) | nur Eigentümer | Vorschlag angelegt; Erfolgstext mit `mailto:`-Link | Vorschlagszeile in `nodes` mit negierter ID. App versendet **keine** Mail | #7 | `NodeHandoverTest::testOwnerHandsNodeOverAndStaysTechContact`, `NodeHandoverTest::testProposalNeedsExactlyOneOtherMember`, `NodeHandoverTest::testNumericRecipientIsResolvedOnlyByTheSelectedType`, `NodeHandoverTest::testNewProposalReplacesTheOldOne`<br>neg: `NodeHandoverTest::testOnlyTheOwnerProposesOrWithdraws` |
| PAR-NODE-11 | `proposeTechC` analog | Eigentümer | Tech-C-Vorschlag angelegt | wie NODE-10 | #7 | `NodeHandoverTest::testOwnerInvitesTechContactByIdWhoAccepts`<br>neg: `NodeHandoverTest::testOnlyTheOwnerProposesOrWithdraws` |
| PAR-NODE-12 | `GET ?section=nodes&action=accept&id=N` (GET-W) | Empfänger des Vorschlags | Owner bzw. Tech-C übernommen; bei `stay_tech_c` bleibt bisheriger Eigentümer Tech-C | SQL Update `nodes`, Vorschlagszeile entfernt | #7 | `NodeHandoverTest::testAcceptedOwnerProposalReplacesTheCurrentTechContact`, `NodeHandoverTest::testOwnerHandsNodeOverAndStaysTechContact`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeHandoverTest::testOnlyTheAddressedMemberAcceptsOrDeclines`, `NodeHandoverTest::testOutdatedProposalIsNeitherAcceptedNorDeclined` |
| PAR-NODE-13 | `GET ?section=nodes&action=decline&id=N` (GET-W) | Empfänger (im Altsystem zusätzlich Eigentümer/Tech-C des Nodes) | Vorschlag verworfen | Vorschlagszeile entfernt | #7 | `NodeHandoverTest::testRecipientDeclines`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeHandoverTest::testOnlyTheAddressedMemberAcceptsOrDeclines` |
| PAR-NODE-14 | `GET ?section=nodes&action=resign&id=N` (GET-W) | Tech-C | `id_tech_c := id_members` (Eigentümer) | SQL Update `nodes` | #7 | `NodeCrudTest::testTechContactResignsAndTheOwnerBecomesTechContactAgain`, `NodeCrudTest::testOwnerRemovesTheTechContact`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeCrudTest::testResignNeedsASeparateTechContactAndARoleOnTheNode`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| PAR-NODE-15 | `resign&id=N&p=1` | Eigentümer, ausstehender Vorschlag | Vorschlag zurückgezogen | Vorschlagszeile entfernt | #7 | `NodeHandoverTest::testOwnerWithdrawsTheProposal`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeHandoverTest::testOnlyTheOwnerProposesOrWithdraws` |
| PAR-NODE-16 | Bestätigungsdialoge (`askDelete`, `askResign`, `askDecline`) | alle Löschen-/Rückgabe-/Ablehnen-Aktionen | Rückfrage vor Ausführung; im Rewrite als Formular mit Bestätigung (A-1) | – | #7 | `NodeCrudTest::testDeleteAsksFirstAndThenRemovesTheNodeWithItsProposal`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `NodeCrudTest::testWritesNeedPostAndAValidToken`, `WriteProtectionTest::testEveryWriteNeedsAValidToken` |

### 3.5 Geräte, IPv4, IPv6, v642 (#9)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-DEV-01 | `GET ?section=devices&id_nodes=N` | Eigentümer/Tech-C des Nodes | Tabelle der IPv4-Geräte inkl. v642 (blau), IPv6-Tabelle, Hilfetexte ein-/ausklappbar (im Rewrite `<details>` statt JS, A-20); Links `http://<ip>/` und `http://[<ip6>]/` | – | #9 | `DeviceOverviewTest::testOwnerSeesDevicesAndAddressesOfTheNode`, `DeviceOverviewTest::testIpv6AndV642SectionsShowTheSameOverview`<br>neg: `DeviceOverviewTest::testForeignMemberMayNotSeeTheNode`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| PAR-DEV-02 | `POST ?section=devices&action=insert` (`do=true`) | Eigentümer/Tech-C | Gerät mit nächster freier IPv4 (Pool `main`) angelegt; Name-Regeln wie NODE-06, je Node eindeutig ohne Groß/Klein; Felder Name, Antenne, Hardware, SSID, MAC, `smokeping` (DNS-Flags und `nodemaster` gibt es nur bei Update, v642 und IPv6) | SQL `insertdevice`, `getnextfreeip` | #9 | `DeviceCrudTest::testOwnerCreatesADeviceWithTheFirstFreePoolAddress`, `DeviceCrudTest::testTechContactCreatesDevicesWithoutMac`<br>neg: `DeviceCrudTest::testForeignMemberMayNotWrite`, `DeviceCrudTest::testFullPoolRejectsTheDevice` |
| PAR-DEV-03 | `GET/POST ?section=devices&action=update&id=N` | Eigentümer/Tech-C | Gerät geändert | SQL `updatedevice` | #9 | `DeviceCrudTest::testOwnerUpdatesADevice`<br>neg: `DeviceCrudTest::testForeignMemberMayNotWrite`, `DeviceCrudTest::testWrongDeviceIsNotFound` |
| PAR-DEV-04 | `GET ?section=devices&action=delete&id=N` (GET-W) | Eigentümer/Tech-C | Gerät gelöscht, IPv4 wieder frei; am Gerät gebundene IPv6-Zeilen bleiben am Node erhalten | SQL: zuerst `UPDATE ip6` (`id_devices` NULL, `id_nodes` = Node des Geräts), dann `deletedevice` (`ips.id_devices` auf NULL per FK) | #9 | `DeviceCrudTest::testDeleteAfterConfirmationKeepsTheIpv6AddressesOnTheNode`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `DeviceCrudTest::testForeignMemberMayNotWrite`, `DeviceCrudTest::testWritesNeedAValidToken` |
| PAR-DEV-05 | `POST ?section=devices&action=move` (`what=IPv4`, Ziel `id_nodes` aus eigenen Nodes) | Eigentümer/Tech-C von Quelle und Ziel (eine Transaktion, A-16) | Gerät wechselt den Node samt IPv4, `nodemaster=false`; an das Gerät gebundene IPv6 wandern mit und behalten die Bindung, ihr `nodemaster` wird `false`; passt eine gebundene IPv6 nach `checkIp6Range` (Modus 0) nicht zum Ziel-Node (z. B. Userblock der Quelle), 409 und nichts ändert sich (A-15; Altsystem: gelöst und am alten Node) | SQL Update `devices` und `ip6` | #9 | `DeviceMoveTest::testOwnerMovesADeviceWithItsAddresses`<br>neg: `DeviceMoveTest::testForeignSourceOrTargetChangesNothing` |
| PAR-DEV-06 | `GET ?section=devices&action=move6&id=N` (Formular), `POST action=move` mit `what=IPv6` (Rewrite: `POST action=move6`, A-20) | wie DEV-05 | IPv6-Eintrag wechselt den Node und löst sich vom Gerät, `nodemaster=false`; nur Adressen aus `2a02:61:0:` (Userblock bleibt, 409); Adresse wird mit `checkIp6Range` (Modus 0) für den Ziel-Node geprüft | SQL Update `ip6` | #9 | `DeviceMoveTest::testOwnerMovesAnIpv6Address`<br>neg: `DeviceMoveTest::testForeignSourceOrTargetChangesNothing`, `DeviceMoveTest::testUserBlockAndV642PairDoNotMove` |
| PAR-DEV-07 | Verweise auf Smokeping | Geräte mit `smokeping=true` | Links `/olsr2/smokeping/?target=<node>.<device>` und `smokeping/?target=…`; bei v642 Suffix `__v4` (extern, siehe EXT-03) | – | #9 | `DeviceOverviewTest::testOwnerSeesDevicesAndAddressesOfTheNode`<br>neg: `DeviceOverviewTest::testForeignMemberMayNotSeeTheNode` |
| PAR-IP6-01 | `POST ?section=ip6&action=insert` | Eigentümer/Tech-C | IPv6-Eintrag an Node (`n-<id>`) oder Gerät (`d-<id>`); Adresse nach `checkIp6Range` Modus 0 (der einzige im Altsystem aufgerufene): EUI-64 `2a02:61:0:ff:`, v642 `2a02:61:0:ee:0:`/`2a02:61:0:ee:1:`, Userblock `2a02:61:<hex Node-ID>:`; bei `d-` übernimmt der Eintrag den Gerätenamen | SQL `insertip6` (Adresse normalisiert per `abbrev`) | #9 | `AddressTest::testOwnerCreatesANodeAddress`<br>neg: `AddressTest::testForeignMemberIsDenied`, `AddressTest::testCsrfIsRequired` |
| PAR-IP6-02 | `POST ?section=ip6&action=update&id=N` | Eigentümer/Tech-C | Name, Flags, Antenne/Hardware/SSID/MAC, Zuordnung geändert; Adresse nur lesbar, eine geänderte Adresse ergibt 422 (U-1 entschieden in #9, A-13; im Altsystem war das Feld nicht gesperrt und der Server übernahm die Adresse) | SQL `updateip6` | #9 | `AddressTest::testOwnerChangesAnAddress`<br>neg: `AddressTest::testChangedAddressIsRejected`, `AddressTest::testForeignMemberIsDenied` |
| PAR-IP6-03 | `GET ?section=ip6&action=delete&id=N` (GET-W) | Eigentümer/Tech-C | Eintrag gelöscht | SQL `deleteip6` | #9 | `AddressTest::testOwnerDeletesAnAddress`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `AddressTest::testForeignMemberIsDenied` |
| PAR-IP6-04 | Adresse außerhalb der erlaubten Bereiche | Eigentümer/Tech-C | Fehlermeldung, nichts gespeichert; eindeutige Adresse (Index `ip6_unique6`) | – | #9 | `AddressTest::testInvalidInsertChangesNothing`<br>neg: `AddressTest::testInvalidInsertChangesNothing`, `AddressTest::testForeignMemberIsDenied` |
| PAR-IP6-05 | EUI-64-Hilfe (`js/eui64.js`) | Formular | Hilfsfunktion berechnet die Adresse aus MAC | – | #9 | `AddressTest::testInsertFormOffersTheEui64Helper`, `devices.test.cjs`<br>neg: `AddressTest::testForeignMemberIsDenied` |
| PAR-V642-01 | `GET ?section=v642&action=insert&id_nodes=N` | Eigentümer/Tech-C | Formular mit bis zu 5 zufälligen freien Pool-IPs | – | #9 | `V642Test::testTechContactCreatesAV642Device`, `V642Test::testEmptyPool`<br>neg: `V642Test::testForeignMemberIsDenied` |
| PAR-V642-02 | `POST ?section=v642&action=insert` | Eigentümer/Tech-C; Limit `MAX_642` = 1 je Node, Admin ohne Limit (**bedingt**: nur, wenn der Admin den Node auch verwaltet, #7) | Gerät mit ausgewählter Pool-IP plus zwei IPv6-Adressen (`2a02:61:0:ee:0:ffff:…` als `s-<name>`, `2a02:61:0:ee:1:ffff:…`) | SQL `insertv642` (Prüfung, dass IP frei ist, sonst Ausnahme) | #9 | `V642Test::testTechContactCreatesAV642Device`, `V642Test::testAdminMayGoOverTheLimit`<br>neg: `V642Test::testOnlyAFreePoolAddressIsTaken`, `V642Test::testForeignMemberIsDenied` |
| PAR-V642-03 | `POST ?section=v642&action=update&id=N` | Eigentümer/Tech-C | Name, Flags, `nodemaster` (im Rewrite vorbelegt, A-18) oder IP geändert; **IP-Wechsel erzeugt Gerät und IPv6 neu** (siehe A-5) | SQL `updatev642` | #9 | `V642Test::testUpdateWithTheSameAddressKeepsTheDevice`, `V642Test::testUpdateWithAnotherAddressRecreatesTheDevice`<br>neg: `V642Test::testUpdateRejectsTakenAddressesAndMainDevices`, `V642Test::testForeignMemberIsDenied` |
| PAR-V642-04 | `GET ?section=v642&action=delete&id=N` (GET-W) | Eigentümer/Tech-C | Gerät und zugehörige IPv6 gelöscht | SQL `deletev642` | #9 | `V642Test::testOwnerDeletesAV642Device`, `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`<br>neg: `V642Test::testForeignMemberIsDenied` |
| PAR-V642-05 | Limit überschritten | Nicht-Admin | Abgelehnt | – | #9 | `V642Test::testLimitStopsASecondDevice`<br>neg: `V642Test::testLimitStopsASecondDevice`, `V642Test::testForeignMemberIsDenied` |

Rechte für Mitglieder-, Node-, Geräte- und IPv6-Zeilen folgen der
Altlogik `fetchMyStuff()`/`checkRights`: Mengen `members`, `owner`, `nodes`,
`devices`, `ip6`; Vorschläge zählen über die negierte Node-ID zu den eigenen
Nodes. Jede Zeile in 3.3–3.5 hat zusätzlich einen Negativtest (fremdes
Objekt → verweigert). Since #10 the Test column names it after the marker `neg:`.

### 3.6 Mailbox-Status (#8)

| ID | Alt-URL / Methode | Rolle, Objektbezug | Erwartetes Ergebnis | Seiteneffekte | Issue | Test |
|---|---|---|---|---|---|---|
| PAR-MAIL-01 | `POST verifymail.php?id=…` (`m` = E-Mail, `i` = Element-ID); GET mit `m`, `i`, `f=1` wird ebenfalls akzeptiert | Mitglied (angemeldet), sonst `{"error":"login required"}` | JSON `{mail, code, formatvalidation, verbose, id, ca}` | SQL `verify` (Cache, Schlüssel `md5(email)`, `SMTP_DAYS`=30), Sitzungscache; **kein** Mailversand (nur `RCPT`) | #8 | `MailboxStatusTest::testAnonymousVisitorGetsStatus401WithoutProbe`, `MailboxStatusTest::testInvalidOrMissingCsrfTokenGetsStatus403WithoutProbe`, `MailboxStatusTest::testMissingEmptyOrNonTextAddressGetsStatus400`, `MailboxStatusTest::testOtherMethodsGetStatus405`, `MailboxStatusTest::testAnswerKeepsKeyOrderAndTypes`, `MailboxStatusTest::testLegacyPathIsGone` |
| PAR-MAIL-02 | Codeabbildung | – | 250 grün (`ca=250` Catch-All); 450/451/452/498 Greylisting = grün (498 = in Wartezeit 15 min); 503/530 orange; 421 Absender-Greylisting; 454/499/550/552/554 rot; 000 und 002 falsches Format; 994 kein MX; 995 inkorrekt; 996 keine Verbindung; 997/998 Verbindungsfehler; 999 unbekannt; 001 ausstehend (Browser fragt alle 2 s) | – | #8 | `MailboxCheckerTest::testAcceptedAddressIsProbedStoredAndRemembered`, `MailboxCheckerTest::testCatchAllReplyCodeIsReportedAndStored`, `MailboxCheckerTest::testNoSuchMailboxTextBecomesCode499`, `MailboxCheckerTest::testGreylistWaitAnswers498WithTheRemainingSecondsAndDoesNotProbe`, `SmtpRecipientProbeTest::testCatchAllDomainIsReported`, `MailboxStatusTest::testUnknownMailHostIsCode994AndStored` |
| PAR-MAIL-03 | Cachelogik | – | Sitzung: Ergebnis 5 min, „ausstehend“ 92 s; DB-Cache 30 Tage; Greylist-Codes werden nicht in `verify` gespeichert | SQL `verify` | #8 | `MailboxCheckerTest::testRememberedResultIsAnsweredWithTheCachedPrefix`, `MailboxCheckerTest::testDatabaseRowIsFreshForThirtyDays`, `MailboxStatusTest::testFreshDatabaseRowIsServedWithoutProbe`, `MailboxStatusTest::testSecondAskInTheSameSessionIsAnsweredFromTheSessionMemory` |
| PAR-MAIL-04 | SMTP-Ablauf | – | Port 25, danach 587; Catch-All-Probe mit `inval-email.test-verify@<domain>` | Netzwerk-Egress zu fremden MX (siehe Abschnitt 9) | #8 | `SmtpRecipientProbeTest::testAcceptedRecipientFollowsTheLegacyDialogue`, `SmtpRecipientProbeTest::testPort587IsTriedWhenPort25RefusesTheConnection`, `MailboxCheckerTest::testProbeFailuresAreShownAndStoredLikeAnyOtherResult` |
| PAR-MAIL-05 | UI-Platzierung | Mitglied | Startseite (HOME-03), Profilformular mit `keyup`/`focusout`-Validierung, Suchliste (Prüfung bei Hover und für alle sichtbaren IDs) | – | #8 | `MailboxStatusPagesTest::testHomePageShowsTheStatusOfTheOwnAddress`, `MailboxStatusPagesTest::testProfileFormShowsTheStatusNextToTheEmailInput`, `MailboxStatusPagesTest::testInsertFormShowsAnEmptyStatusForTheTypedAddress`, `MailboxStatusPagesTest::testSearchRowsEachCarryTheirOwnStatusAndTheScriptLoadsOnce`, `mailbox-status.test.cjs` |
| PAR-MAIL-06 | `php verifymail.php <email> <id> <debug> <forcesmtp>` (CLI) | Betrieb, kein Login | Ausgabe als JSON wie MAIL-01; getrackter Vertrag, siehe Abschnitt 5 | wie MAIL-01 | #8 | `VerifyMailboxCommandTest::testPrintsExactlyOneJsonLineWithTheKeysOfTheBrowserAnswer`, `VerifyMailboxCommandTest::testFreshDatabaseAnswerIsUsedUntilForcesmtpIsOne`, `MailboxCommandTest::testFreshDatabaseAnswerIsPrintedWithoutAnyProbe`, `MailboxCommandTest::testForcesmtpSkipsTheFreshDatabaseAnswer` |

## 4. Login-Verträge

### 4.1 Browser-Login (bestätigt)

* `POST /` und `POST /index.php` mit `nickname`, `password`, `CSRFtoken`.
* Erfolg: Antwort 301 auf die angeforderte URI **und** genau der Header

  ```
  X-Login-OK: User=<nickname>; Id=<members.id>
  ```

  Das Format ist zeichengenau (Semikolon plus ein Leerzeichen, keine
  Anführungszeichen) und Teil des Tests `auth.feature › Browser-Login mit
  Legacy-Header`.
* Fehler: Seite mit „User/Password missmatch“ plus `X-Login-Failed:
  User/Password error`; fehlender Token 406; falscher Token 401.

### 4.2 Sessionloser Aufrufer (unbestätigt)

Der Python-Nachfolger (`portal.funkfeuer.at`) bietet zusätzlich `POST
/api/login-check` (200 mit Header, 401, 503). Ob ein externer Aufrufer
(z. B. ein anderes System) den Header ohne Browser-Sitzung auswertet, ist
**nicht bestätigt**. Der Rewrite liefert vorerst nur den Browser-Vertrag
(4.1). Ein sessionloser Endpunkt wird erst nach Bestätigung durch den
Betrieb (Abschnitt 9, O-1) als eigene Zeile `PAR-AUTH-12` ergänzt; bis dahin
ist er **kein** Abnahmekriterium; die offene Frage blockiert aber den Cutover
(O-1).

## 5. Externe Links und CLI

| ID | Ziel / Aufruf | Sichtbarkeit | Vertrag | Issue | Test |
|---|---|---|---|---|---|
| PAR-EXT-01 | Menü „VoIP“ → `https://voip.funkfeuer.at/extensions/` | Mitglied | Linkziel unverändert, kein internes Rendering | #5 | `NavigationTest::testVoipAndPhonebookAreUnchangedExternalLinks` |
| PAR-EXT-02 | Menü „Phonebook“ → `https://voip.funkfeuer.at/phonebook/` | Mitglied | Linkziel unverändert | #5 | `NavigationTest::testVoipAndPhonebookAreUnchangedExternalLinks` |
| PAR-EXT-03 | Smokeping (`/olsr2/smokeping/?target=<node>.<device>`, `smokeping/?target=…`, `__v4` bei v642) | Geräte mit `smokeping` | Linkziele unverändert, Daten liefert ein anderes System | #9 | `DeviceOverviewTest::testOwnerSeesDevicesAndAddressesOfTheNode` |
| PAR-EXT-04 | Antragsformular (Link bei „unbestimmt“, HOME-01) | Mitglied ohne Rolle | Linkziel unverändert | #5 | `HomePageTest::testMemberWithoutRoleSeesTheApplicationForm` |
| PAR-EXT-05 | Kopfzeile/Logo mit Symbolen von `portal.funkfeuer.at` | alle | Externe Bildreferenzen bleiben erhalten oder werden bewusst ersetzt (nicht abnahmerelevant) | #5 | `NavigationTest::testHeaderLoadsNoExternalImages` |
| PAR-EXT-06 | `php verifymail.php …` (MAIL-06) | Betrieb | Getracktes Mailbox-Prüf-CLI mit stabilem Aufruf- und JSON-Vertrag | #8 | `VerifyMailboxCommandTest::testPrintsExactlyOneJsonLineWithTheKeysOfTheBrowserAnswer`, `MailboxCommandTest::testFreshDatabaseAnswerIsPrintedWithoutAnyProbe` |

MeetMe ist im Menü auskommentiert und deshalb **kein** Link (siehe EXCL-01).

## 6. Ausnahmen (nicht Teil des Rewrites)

| ID | Gegenstand | Begründung | Bedingung für Neubewertung |
|---|---|---|---|
| PAR-EXCL-01 | Interne Schreibpfade `section=voip`, `voip_sip`, `meetme` samt `insert/update/delete`-Methoden und Tabellen | Menü verweist extern oder ist auskommentiert; die DB-Objekte fehlen im Schema-Dump; die VoIP-Abfragen wurden bereits aus den Rechtemengen entfernt (`5db7d2e`) | Nachweis, dass Objekte in Produktion existieren **und** ein aktiver Aufrufer sie nutzt (O-6) |
| PAR-EXCL-02 | `section=phonebook` intern | Nur externer Link aktiv | wie oben |
| PAR-EXCL-03 | Unversioniertes Erinnerungs-CLI `sendactivatemail.php` und `classes/mailtemp` | Nicht im Referenzstand versioniert; nicht Bestandteil des Rewrites und wird nicht ausgeliefert | Aktiver Vertrag wird belegt (O-4) |

## 7. Bewusste Abweichungen

| Nr. | Altverhalten | Rewrite | Betroffene IDs |
|---|---|---|---|
| A-1 | Löschen, Rückgabe, Annehmen, Ablehnen usw. per GET | Alle Schreibaktionen per POST mit CSRF-Token; alte GET-URLs lesen nur bzw. leiten auf die Bestätigungsseite | alle „GET-W“ |
| A-2 | Übergabeentscheidung (Annehmen/Ablehnen) auch durch Eigentümer/Tech-C des alten Nodes (`checkRights(-id)`) | Nur der Empfänger entscheidet; Eigentümer kann nur vorschlagen/zurückziehen | NODE-12, NODE-13, NODE-15 |
| A-3 | Impersonation: Rechte unklar vermischt | Admin behält Adminrechte, Objektrechte folgen der wirksamen Mitglieds-ID, keine Zielrollen, `USER_ROLES`-Sperre für Rollen-ID > 2 bleibt, Wechsel ist sichtbar und umkehrbar | MEM-08, MEM-09, NAV-07 |
| A-4 | Parameter teils per String-Verkettung in SQL (u. a. Gruppenfilter der Suche) | Alle Parameter gebunden; Gruppenfilter als validierte ID-Liste | MEM-14, MEM-16 |
| A-5 | v642-Änderung kann das Gerät samt IPv6 neu erzeugen und verliert Geräte-ID und `nodemaster` | Änderung bricht mit klarer Meldung ab, solange weitere IPv6-Einträge am Gerät hängen | V642-03 |
| A-6 | Alte Lese-URLs und Mail-Links | Nur ausgewählt abgebildet (Liste in #5/#7, für Nodes in Abschnitt 7.3; alles andere 404) | NAV-*, NODE-10 |
| A-7 | LDAP/DB-Teilfehler bleiben teils still (Teilzustand) | Teilfehler werden explizit gemeldet; keine Mail, wenn die LDAP-ID-Zuordnung scheitert (wie bisher) | MEM-02, MEM-03, MEM-05, MEM-11 |
| A-8 | `verifymail.php` nimmt GET und POST an, erlaubt jedem Mitglied `f=1` (neue Prüfung am Cache vorbei) und antwortet auch auf Fehler mit HTTP 200 | Nur `POST /mailbox-status` mit CSRF-Token (A-1); kein `force` im Browser, nur die CLI kennt `forcesmtp`; 401 (nicht angemeldet), 403 (Token), 400 (Adresse fehlt), 405 (andere Methoden); Antwort mit `Cache-Control: private, no-store`; der alte Pfad `verifymail.php` ist nicht abgebildet (A-6, 404) | MAIL-01 |
| A-9 | Eingabe nur mit `FILTER_VALIDATE_EMAIL` geprüft; die Adresse wird nach PHP ein zweites Mal dekodiert (aus `+` wird ein Leerzeichen); Formatfehler (`000`) landen in `verify`; Adresse und Element-ID gehen ungekürzt in die Antwort | Strengere Eingabe: druckbares ASCII ohne `<`, `>`, `"`, höchstens 254 Zeichen (lokaler Teil 64, Domain 253), keine IP-Literal- und keine rein numerische Domain, sonst `000` ohne DNS-Abfrage und ohne Eintrag in `verify`; kein doppeltes Dekodieren; `mail` und `id` im JSON ohne Steuerzeichen und gekürzt (254 und 100 Zeichen); Zeilen in `verify` ohne Zeit oder Code gelten als nicht vorhanden | MAIL-01, MAIL-02, MAIL-03 |
| A-10 | Die SMTP-Prüfung verbindet sich mit jeder Adresse, die das DNS nennt (auch privat, Loopback, Link-Local), hat keine Gesamtgrenze für die Dauer (bis 25 s je Antwort), schätzt mehrzeilige Antworten über die Puffergröße, sendet `MAIL FROM: <…>` mit Leerzeichen, übernimmt Antworttexte ungekürzt und setzt die Adresse ungeschützt in das Muster der `499`-Erkennung | Verbunden wird nur mit öffentlichen Unicast-Adressen (`PublicNetworkGuard`, doppelt geprüft, Ziel immer ein IP-Literal; Ablehnung = `996`); feste Grenzen: 5 MX-Hosts, 2 Adressen je Host, 6 Verbindungen, 5 s Verbindung, 10 s je Antwort, 30 s gesamt, 510 Oktette je Zeile, 32 Zeilen je Antwort, 16 KiB je Sitzung; Antworten werden bis zur Schlusszeile gelesen; `MAIL FROM:<…>` ohne Leerzeichen; Antworttexte ohne Steuerzeichen auf 300 Zeichen gekürzt; die `499`-Erkennung maskiert die Adresse | MAIL-02, MAIL-04 |
| A-11 | Der Browser schreibt Serverantworten per `innerHTML` in die Seite (Markup aus fremden SMTP-Antworten würde ausgeführt); Symbole aus Font Awesome; `000` fällt auf das Standardsymbol; alle Zeilen der Suchliste fragen gleichzeitig an | Antworten erscheinen nur als Text (`textContent`, `title`); je Code ein Unicode-Symbol, eine Farbklasse und ein deutsches Textlabel statt Font Awesome; `000` und `002` zeigen beide „falsches Format“; `role="status"`; höchstens 4 gleichzeitige Anfragen; `001` wird höchstens 60-mal abgefragt (rund 2 min), dann „Zeitüberschreitung“; 401 und 403 haben eigene Meldungen | MAIL-02, MAIL-05 |
| A-12 | `php verifymail.php <email> <id> <debug> <forcesmtp>`: der SMTP-Dialog (Debug) steht auf stdout und vermischt sich mit dem JSON; ein fehlendes Argument druckt einen Hinweis und endet mit Exit-Code 0; „wahr“ ist jeder Wert, der `== 1` ist | `php bin/console app:mailbox:verify <email> [<id>] [<debug>] [<forcesmtp>]` mit derselben Reihenfolge; stdout enthält genau eine JSON-Zeile, der Dialog geht bei `debug` = `1` nach stderr; Exit-Code 0 für jedes Prüfergebnis, ein fehlendes Argument ist ein Aufruffehler (≠ 0); nur der Wert `1` schaltet `debug` und `forcesmtp` ein; **kein** Alias `verifymail.php` (O-13) | MAIL-06, EXT-06 |
| A-13 | The IPv6 update accepts a changed address (U-1) | The address is read-only; a changed address gives 422 and nothing is written; the binding (`n-`/`d-`) can still change | IP6-02 |
| A-14 | No kind check: the paths for main devices could change, delete or move v642 devices, apply `updatev642` to a main device (this destroys it) and bind IPv6 to a v642 device | v642 devices only through `section=v642`, main devices only through `section=devices`, the derived v642 pair only through v642 (else 404); `d-` on a v642 device gives 422, unless the address is already bound to it | DEV-03..06, IP6-01..03, V642-03, V642-04 |
| A-15 | A device move unbinds the bound IPv6 rows from the device and leaves them on the old node | Bound IPv6 rows move with the device and keep the binding; their `nodemaster` becomes `false`. If `checkIp6Range` (mode 0) does not allow one of them on the target node, the whole move is refused with 409 and nothing changes, as with `move6` (decision on O-4 in #9, „bei Moves Zuordnungen erhalten“) | DEV-05 |
| A-16 | Form GETs do not check a node right; a move checks only the source; `n-`/`d-` accept any id; „Verschieben“ shows already with one node plus a proposal row | Each page and each POST checks `managed()` on the node of the object (the `id_nodes` parameter does not count on object pages); a move locks and checks source and target in one transaction (foreign gives 403, nothing changes); target = another positive node id (same or missing gives 422); a binding only to the node of the row or to its main devices; move links only with more than one own real node | DEV-01..06, IP6-01..03, V642-01..04 |
| A-17 | MAC checked only in the browser; some input checked only in the browser; pool errors and constraint violations show as database errors | The server checks the name (as NODE-06), text lengths (255), MAC (format as `js/main.js`, stored in lower case with colons, empty gives NULL), IPv6 (normalised, mode 0) and for v642 a free pool IP (else 422); uniqueness gives 422 on the field; empty pool or IP taken in the meantime gives 409; the server sets the `d-` name | DEV-02, DEV-03, IP6-01, IP6-04, V642-02, V642-03 |
| A-18 | The v642 update form does not load `nodemaster`, so each save resets it | The form shows the stored value (O-13 of the ticket notes) | V642-03 |
| A-19 | `getnextfreeip` and the v642 selection have no lock (two inserts on different nodes can collide) | Pool writes also take `pg_advisory_xact_lock(642000009)`; no schema change | DEV-02, V642-02, V642-03 |
| A-20 | IPv6 move with `POST action=move&what=IPv6`; help tables with JS | `POST ?section=devices&action=move6&id=N` with CSRF; help as `<details>` | DEV-01, DEV-06 |

Die Abweichungen betreffen Methode, Rechtekreis, Eingabeprüfung, Darstellung und Fehlerbehandlung, nicht
die Sichtbarkeit von Bedienfunktionen. Weitere Abweichungen gibt es nicht;
Altverhalten ohne Entscheidung (Abschnitt 7.1) wird bis zu einer Entscheidung
1:1 übernommen.

### 7.1 Altverhalten ohne festgelegte Rewrite-Entscheidung

| Nr. | Altverhalten | Vorgabe |
|---|---|---|
| U-1 | Server akzeptiert beim IPv6-Update eine geänderte Adresse; laut Hilfetext ist das Feld gesperrt, im Formular von `2cb614b` aber nicht (IP6-02) | **Decided in #9:** the field is read-only; a changed address gives 422 „Die Adresse kann nicht geändert werden; bitte Eintrag löschen und neu anlegen.“ and nothing is written (A-13) |
| U-2 | Superuser: Fehlschlag der Mitgliedsrechteprüfung wird still ignoriert (MEM-18) | **Entschieden in #6:** Felder oder Rollengruppen außerhalb des erlaubten Satzes ergeben 403, nichts wird still verworfen (`mini` und `_csrf_token` sind erlaubt) |
| U-3 | Vorschlag wird als `nodes`-Zeile mit negierter ID gespeichert (NODE-10/11) | **Entschieden in #7:** Die Speicherform bleibt unverändert (Abschnitt 7.3), damit Alt- und Neusystem dieselben Zeilen lesen; das DB-Schema bleibt kompatibel (O-8) |

### 7.2 Umsetzung in #6 (Mitglieder, Delegation, Impersonation, Reset)

Die Matrixzeilen AUTH-09..11, NAV-07 und MEM-01..18 sind mit PHPUnit-Tests gegen den echten Stack belegt
(`tests/Http/{MemberCreateTest,MemberProfileTest,MemberSearchTest,MemberDeleteTest,ImpersonationTest,PasswordResetTest}`,
Teilfehler in `MemberAccountsFailureTest`). Since #10 the Test column names the concrete tests (section 7.6).
Festlegungen, die über die Matrix hinausgehen:

- **HTTP-Codes:** 200 Erfolg; 422 Validierung/Vorbedingung (Formular mit Werten und Fehlern); 409 Löschen nicht möglich
  (Rollen 1–8, Nodes/Tech-C inkl. Vorschlagszeilen mit negativer ID, eigenes oder imitiertes Konto, ); 403
  fehlendes Recht oder ungültiges CSRF-Token; 404 unbekannte ID; 502 mit `data-status="failed|partial"` bei Backend-Fehlern.
- **Reihenfolge und Teilfehler (A-7):** Validierung und Rechte vor jedem Schreibzugriff, dann LDAP, dann SQL. Bleibt nach einem
  Fehler ein Teil bestehen (Anlegen: LDAP-Konto ohne Datenbankzeile oder ohne ID; Ändern; Löschen; Reset ohne Mail),
  meldet die Seite `partial` und nennt den Zustand; es gibt kein stilles Zurückrollen und keine Wiederholung. Beim Anlegen
  entfällt die Mail, wenn die ID-Zuordnung scheitert.
- **Löschen ohne LDAP-Konto** (z. B. `testsqlonly` oder nach einem Teilfehler) überspringt den LDAP-Schritt und löscht nur
  die Datenbankzeile; so lässt sich ein Teillösch-Zustand über die Oberfläche abschließen.
- **Reset-CSRF:** Cookie `CSRFreset` plus Formularfeld `CSRFtoken` (Token-ID `password_reset`, einmalig). Das
  Legacy-Cookie `CSRFtoken` wird nicht verwendet, damit ein offenes Login-Formular nicht überschrieben wird.
  Fehlt Cookie oder Feld: 406; Abweichung: 401. Angemeldete erhalten für `pwdreset` 404 (GET) bzw. 405 (POST).
  Es gibt **kein Rate-Limit**; das ist ein offener Betriebspunkt.
- **Impersonation:** Sitzungsschlüssel `impersonated_member_id`; Rechte folgen der Ursprungsrolle, Objektbezug der wirksamen
  ID, nur für Admins (A-3). Der Wechsel leitet nach `?section=nodes` (seit #7 vorhanden).
- **Superuser und E-Mail (MEM-07), gewollt:** Ein Superuser darf die E-Mail jedes Mitglieds ändern, etwa wenn eine Adresse
  dringend korrigiert werden muss. Das beruht auf Vertrauen und Sanktionen unter Menschen, nicht auf einer technischen
  Sperre; eine Rollenprüfung des Zielmitglieds wird bewusst nicht ergänzt.
- **Mailstatus:** Der `data-mail-status`-Platzhalter wird seit #8 befüllt (Abschnitt 7.4).
- **Konfiguration:** `USER_ROLES` (JSON), `MEMBER_SUBSCRIBE_MAIL`, `MAIL_FROM_NAME`, `PORTAL_URL` (siehe teststack.md). Ob der
  Standardwert von `USER_ROLES` der Produktion entspricht, ist offen (O-9), ebenso Mailrelay (O-5) und LDAP-ACLs (O-2).

### 7.3 Umsetzung in #7 (Nodes, Standort, Tech-C, Eigentumsübergabe)

Die Matrixzeilen NODE-01..16 und HOME-04 sind mit PHPUnit-Tests gegen den echten Stack belegt
(`tests/Http/{NodeOverviewTest,NodeCrudTest,NodeHandoverTest}`, Sperren und Transaktionen in `NodeWriteTest`); die
Matrix-ID steht als Kommentar am Test. Since #10 the Test column names the concrete tests (section 7.6). Geschrieben wird
ausschließlich über `insertnode`, `updatenode`, `deletenode` und, wie im Altsystem, direkt in `nodes` (Vorschlag,
Annahme, Rückgabe). Festlegungen, die über die Matrix hinausgehen:

- **Rechte:** Eigentümer und Tech-C ändern und löschen einen Node und geben die Tech-C-Rolle zurück. Nur der Eigentümer
  schlägt vor und zieht zurück; nur der Empfänger nimmt an oder lehnt ab (A-2). Admins haben kein Sonderrecht; beim
  Identitätswechsel gilt die wirksame Mitglieds-ID (A-3). `id_members` an der Liste ist nur für die eigene ID erlaubt
  (sonst 403). Ein beim Anlegen mitgesendetes `id_members` wird ignoriert: Eigentümer und Tech-C ist immer das
  anlegende Mitglied. Löschen bietet die Oberfläche wie bisher nur dem Eigentümer an.
- **Positive und negative IDs:** `id` in der URL ist immer eine positive Node-ID; alles andere ergibt 404, auch für
  Mitglieder, die in einer Vorschlagszeile stehen. Ein Vorschlag wird nur über seinen Node angesprochen und nie als
  Node gelistet, geändert oder gezählt. (Das Altsystem ließ Vorschlagszeilen über ihre negative ID ändern und löschen.)
- **Speicherform des Vorschlags (U-3), unverändert:** Zeile in `nodes` mit `id` = −Node-ID, `name` = diese ID als Text,
  `map` = false, Koordinaten leer. Tech-C-Einladung: `id_members` = Eigentümer, `id_tech_c` = Empfänger.
  Eigentümerwechsel: `id_members` = Empfänger, `id_tech_c` = bisheriger Eigentümer (`stay_tech_c`) oder Empfänger.
  Je Node gibt es höchstens einen Vorschlag; ein neuer ersetzt den alten (wie bisher, jetzt mit Hinweis).
- **Stale proposals:** The confirmation is tied to the node, the terms and the PostgreSQL row version. Even a reissue
  with identical terms invalidates the previous confirmation. Accepting, declining or withdrawing with a stale version
  returns 409 and writes nothing. A row inconsistent with the current owner is not a proposal. If the actor is no
  longer allowed to decide, the response is 403. A table rewrite can change the row version; reopen the confirmation
  before deciding again.
- **Transaction:** A write to an existing node locks that node first (`SELECT … FOR UPDATE`), then checks the
  role, preconditions and proposal and writes in the same transaction. Creation is a single `insertnode` call;
  there is no existing node to lock. See the convention for #9 in [teststack.md](teststack.md).
- **HTTP-Codes:** 200 Erfolg; 422 Eingabefehler (Formular mit Werten); 409 Vorbedingung verletzt (Löschen mit Geräten
  oder IPv6, kein eigener Tech-C, Vorschlag fehlt oder wurde ersetzt); 403 fehlendes Recht oder ungültiges CSRF-Token;
  404 unbekannte oder nicht positive ID; 502 mit `data-status="failed"` bei Datenbankfehlern (nichts geändert).
- **URLs (A-1, A-6):** Alle alten Node-URLs bleiben erhalten: `?section=nodes[&id_members=N]` und
  `&action=insert|update|delete|resign|accept|decline|proposeOwner|proposeTechC[&id=N]`. GET liest nur; für `delete`,
  `resign`, `accept` und `decline` zeigt GET die Bestätigungsseite (ersetzt `askDelete`/`askResign`/`askDecline`),
  geschrieben wird per POST mit CSRF-Token. Zurückziehen ist die neue Aktion `withdraw`; die alten Eigentümer-Links
  `resign&id=N&p=…` und `decline&id=N&p=…` führen auf ihre Bestätigungsseite. `?section=devices&id_nodes=N` folgt in #9.
- **Proposal recipient:** Select member ID, nickname or email explicitly (`recipient_type` is `id`, `nickname` or
  `email`; `id_tech_c` still holds the lookup value). The lookup uses only that field and only members with `id > 0`.
  Nickname and email matches ignore case. An email shared by multiple members is rejected. The owner cannot propose
  to themselves. The current Tech-C cannot be invited to that role again, but can receive an ownership offer.
  The app does not send mail.
- **Name and coordinates:** Names are checked case-insensitively and stored as entered. The rule produces a valid
  domain name. Each coordinate field is optional and accepts a comma or dot with the same limits as `verifyForm`.
  Invalid DMS values give 422. The form renders saved DMS values as decimals, not scientific notation. The list
  only shows a position when degrees are nonzero and both minutes and seconds are present. The browser converts
  decimal degrees and DMS in `assets/nodes.js`. Clearing a decimal field clears its three DMS fields; an invalid
  decimal value blocks submission. The conversion and these edits are covered by `tests/Js/nodes.test.cjs`.
- **Annahme eines Eigentümerwechsels** setzt den Tech-C wie im Altsystem neu (neuer oder bisheriger Eigentümer); ein
  davor eingetragener dritter Tech-C entfällt. Die Tech-C-Rückgabe lässt einen offenen Vorschlag unberührt.
- **Home page (HOME-04):** The notice counts the same proposals shown for decision on the Nodes page, including
  ownership offers without `stay_tech_c`. The notice links to that page. The location overview stays on the Nodes page.
- **Offen (O-12):** Nach einem Vorschlag zeigt die Erfolgsseite wie bisher Name und E-Mail des Empfängers. Wer einen
  Node besitzt, kann so zu jeder ID oder jedem Nickname Name und E-Mail abfragen.

### 7.4 Umsetzung in #8 (Mailboxstatus für Browser und CLI)

The matrix rows MAIL-01..06 and EXT-06 are covered by PHPUnit tests against the real stack
(`tests/Http/{MailboxStatusTest,MailboxStatusPagesTest}`, `tests/Stack/{MailboxCommandTest,DbalVerifyCacheTest,SessionLockTest}`),
by unit tests of the check and of the SMTP probe (`tests/Mailbox/*`) and by fake-DOM tests of the script
(`tests/Js/mailbox-status.test.cjs`). The matrix ID is in the comment of each test; since #10 the Test
column names the concrete tests (section 7.6). The status contract is the legacy behaviour of the reference state `2cb614b`
(`verifymail.php`, `classes/VerifyMailbox.php`, `js/main.js`) as fixed in MAIL-01..06. The points below name what goes
beyond it or differs (A-8 to A-12). Commands and a demo are in [teststack.md](teststack.md).

- **Entry points:** `MailboxController` (browser, `POST /mailbox-status`, route `app_mailbox_status`) and `VerifyMailboxCommand`
  (`app:mailbox:verify`) only translate input and output. Both call `App\Mailbox\MailboxChecker`, which owns the rules below.
  The browser passes the member's session as short-term memory; the CLI passes none, as in the legacy script.
- **Browser contract (MAIL-01, A-8):** Form fields `m` (address), `i` (opaque id of the caller, returned as `id`) and
  `_csrf_token` (token id `mailbox_status`). Answers: 401 `{"error":"login required"}`, 403 `{"error":"invalid csrf token"}`,
  400 `{"error":"missing address"}`, 405 for other methods. Every probe outcome is a 200 with `{mail, code, formatvalidation,
  verbose, id, ca}` in this key order. `code` (three digits, also `"001"` and `"000"`) and `ca` are strings and
  `formatvalidation` is a boolean, because the legacy script compares the codes as strings. Any logged-in member may ask
  about any address, as before; impersonation does not matter here. The status is display only: saving a profile never
  probes the address and does not depend on a result (`MemberProfileTest`).
- **Contract version:** The status contract of this section (fields, codes, wait windows, error answers and the CLI line) is
  version **2**. Version 1 is the legacy `verifymail.php` of the reference state (MAIL-01..06); version 2 adds the deviations
  A-8 to A-12. The JSON keeps exactly the six legacy keys, because the script and possible CLI callers compare the field set.
  So the version is not a JSON field: the browser endpoint sends it in the header `Mailbox-Status-Contract: 2` on every answer
  (errors too), and `app:mailbox:verify --help` names it. The value is `MailboxStatus::CONTRACT_VERSION`. A change of a
  field, a code, a wait window or an error answer needs a new version.
- **Codes (MAIL-02):** The server produces `000` (format), `001` (check running), `250`, the reply codes of the remote server,
  `498` (greylist wait, text `Greylist-Wartezeit: <N>sek`, `ca` `"0"`), `499` (the reply text says that the mailbox does not
  exist), `994` (no MX record and the domain does not resolve, or a null MX), `996` (no usable address: not resolvable or
  refused by the guard), `998` (every connection attempt failed) and `999` (the dialogue broke off or the peer did not speak
  SMTP; text `failed: <line>`). As in the legacy PHP, nothing produces `002`, `995` and `997`; the script still maps them
  (row MAIL-02). The own codes and the rule for server reply codes are in `App\Mailbox\ResultCode`. Symbol, colour class
  and German label per code are in `assets/mailbox-status.js` and pinned by its test.
- **Caches (MAIL-03):** Order: format, greylist wait of the session, short-term result or "running" marker of the session,
  database row, probe. Windows (contract version 2): 5 min for a result, 92 s for the marker (a probe, DNS included, has a
  hard limit of 45 s from its start, so the marker outlives it, as before), 15 min for the greylist wait and 30 days for a `verify` row
  (`MailboxChecker::CACHE_DAYS`; the database clock measures the age). A greylist answer (450, 451, 452, 454 or the text
  "greylist") says nothing about the mailbox and is not stored; every other answer is stored. The key is `md5(address)` of
  the exact validated text, table and columns are unchanged, and the write is one `INSERT … ON CONFLICT (hash) DO UPDATE`.
  Rows without time or code count as missing. The short-term memory is the session attribute `mailbox_status` (plain arrays,
  at most 200 entries per list). The session is released before the probe (as `session_write_close()` before) and opened
  again to store the result, so a probe of up to 45 s does not block the other requests of the member (`SessionLockTest`).
- **SMTP probe (MAIL-04, A-10):** It sends `HELO`, `MAIL FROM`, `RCPT TO`, `RSET` and `QUIT` and never `DATA`, `VRFY`, `AUTH` or
  `STARTTLS`; a test pins every command that is written. The flow is the legacy one: MX by preference (A/AAAA when there is no
  MX), port 25 then 587, the catch-all probe `inval-email.test-verify@<domain>` (skipped after 421 or 550 on the first
  `MAIL FROM`), then the address itself. `MAIL FROM` and the `HELO` name come from `MAIL_FROM` (the domain of that address is
  the `HELO` name, so it must be an address on a domain with working DNS) and never from a request. The code resolves DNS
  itself (`NetDnsLookup`, through the resolvers of `/etc/resolv.conf`) and connects to the validated IP literal, never to a
  host name.
- **Guard and caps (A-10):** The target of a probe is chosen by whoever controls the DNS zone of the address, and every member
  may ask about any address. Without a guard an MX record would turn the endpoint into a scanner for the internal network.
  `PublicNetworkGuard` therefore allows global unicast addresses only: the deny list is in the class (IANA special-purpose
  blocks; IPv4-mapped, NAT64, 6to4 and Teredo addresses are refused as a whole), text that is not a canonical IP literal is
  refused, and every doubt is a refusal. The guard runs in the resolver and again in `StreamSmtpConnector` right before the
  connect. No setting allows private or loopback targets, and no test connects to a real mail server. The caps keep one probe
  small: 5 MX hosts, 2 addresses per host (IPv4 first), 6 connects, 5 s per connect, 10 s per reply, 5 s per DNS lookup
  (MX, or A and AAAA of one host), 15 s for all DNS lookups, 30 s for connects and dialogue together, and 45 s for the whole
  check from its start (`SmtpRecipientProbe::CHECK_SECONDS`; DNS that overruns its 15 s takes the time from SMTP), 510 octets
  per line, 32 lines per reply, 16 KiB per session. Texts
  of remote servers lose their control characters and are cut at 300 characters (the width of `verify.text`) before they are
  shown or stored. The log holds domain and code only.
- **Display (MAIL-05, A-11):** The fragment `templates/_mailbox_status.html.twig` renders `<span data-mail-status …>`.
  Parameters: `address` (required, may be empty), `id` (member id or empty) and `input` (optional DOM id of the e-mail input
  that is checked while the member types). The attributes `data-url` and `data-token` carry the endpoint and the CSRF token.
  It is used on the home page (HOME-03), in the profile form (update and insert) and in every row of the search list; each
  page loads `assets/mailbox-status.js` once. The script writes text only (`textContent`, `title`); the `verbose` of the
  server is the tooltip. Home and profile check once on load. The form checks 3 s after the last `input` event (the legacy
  form listened to `keyup`) and at once on `focusout` when the address changed. The search list checks all rows through a queue
  of 4 requests at a time, and `mouseover` moves a row to the front. A request is cancelled after 90 s, `001` is asked again
  every 2 s at most 60 times. The client-side format rule is the legacy profile rule without quoted local parts and IP
  literals; a malformed address shows "falsches Format" without a request.
- **CLI (MAIL-06, EXT-06, A-12):** One JSON line on stdout; the SMTP dialogue goes to stderr when `debug` is `1`. `forcesmtp` = `1`
  skips the database cache only (the CLI has no session); the browser has no such switch. The result is stored as in the browser.
- **Kept legacy behaviour, worth knowing:** Connection failures (994, 996, 998, 999) are stored and stay valid for 30 days (the
  Python portal reportedly does not cache 994–998; the reference state does). Any member can probe any address, and there is no
  rate limit (compare the reset in 7.2). A catch-all domain shows
  "verifiziert, CatchAll erkannt" in the colour of `250`. `ca` is the reply code of the catch-all probe, `0` when it was skipped.
- **DNS in the test stack:** DNS does not leave the stack. The containers ask Docker's embedded DNS server (`127.0.0.11`), and
  Docker does not forward questions from a container that is only on an `internal` network (checked with Docker Engine
  29.1.3; older engines forwarded them). A lookup of a public name fails at once, so `…@nxdomain.invalid` (and any other
  domain) ends as `994`. `NoEgressTest` pins this for `dns_get_record()` and for `NetDnsLookup`, so an engine that forwards
  makes the stack probe fail. The adapter tests (`NetDnsLookupTest`) use a DNS server on `127.0.0.1` only.
- **Libraries (evaluated 2026-12):** The issue asks for a maintained library first and a narrow adapter otherwise.
  - SMTP recipient probe: no suitable library, so the probe is a narrow adapter (`SmtpRecipientProbe`, `SmtpSession`,
    `StreamSmtpChannel`). `zytzagoo/smtp-validate-email` (the most used one) is GPL-3.0, has had no release since 2022-09,
    dials the MX host names from `getmxrr()` (a second resolution after any check, no hook for the guard), sends `NOOP` and
    `EHLO`/`STARTTLS` by default and waits up to 300 s per command with no limit for the whole probe.
    `ddtraceweb/smtp-validator-email` (last release 2021-01) and `tintnaingwin/email-checker` (abandoned) are not maintained;
    the other hits are SDKs of paid services, which would send member addresses to a third party. The SMTP transport of
    `symfony/mailer` is built to send mail: it starts with `EHLO` and may start TLS, dials a host name, has a timeout per read
    only (a server that sends one line at a time can stretch it) and has no size limits for replies.
  - DNS with a time limit: `mikepultz/netdns2` (v2.0.8, 2026-02, MIT, PHP 8.1, no dependencies) is used. It takes the name
    servers, the port and a timeout per socket operation, so `NetDnsLookup` divides the time of a lookup by the waits per server
    and the number of servers. Limit: after a truncated UDP answer, the library reads the TCP answer without a time limit once
    the first bytes have come; only the configured resolvers (the operator's own) can cause that, not the zone of an address.
    `amphp/dns` (v2.4, 2026-10, MIT) and `react/dns` (v1.14, 2025-11, MIT) can cancel a whole lookup, but bring an event loop
    and further packages (3 and 7 direct dependencies) into a synchronous PHP-FPM application. `jdwx/dns-query` (v2.0, 2026-09, BSD-2-Clause)
    needs `ext-sockets`, which the image does not have. `dns_get_record()` has no time limit of its own: it waits as long as
    the resolver configuration of the server says.
- **Clock:** `MailboxChecker` and `SessionShortTermState` take `Psr\Clock\ClockInterface`, which FrameworkBundle aliases to the
  `clock` service; tests pass a fixed clock. `psr/clock` is installed through `symfony/clock`, not as a direct requirement.
- **Tests per deviation (rule 2 in section 10):** A-8: `MailboxStatusTest` (401, 403, 400, 405, `no-store`, contract header,
  `testNoParameterForcesANewProbe`, `testLegacyPathIsGone`). A-9: `MailboxAddressTest`, `MailboxCheckerTest` (format first and never
  stored, echo of `mail` and `id`), `MailboxStatusTest::testPlusSignInTheAddressSurvives`, `DbalVerifyCacheTest`. A-10:
  `PublicNetworkGuardTest`, `StreamSmtpConnectorTest`, `DnsMxResolverTest`, `NetDnsLookupTest`, `SmtpRecipientProbeTest`,
  `SmtpSessionTest`, `ReplyTextTest`, `ResultCodeTest`, `NanosecondsTest`. A-11: `tests/Js/mailbox-status.test.cjs`, `MailboxStatusPagesTest`. A-12: `VerifyMailboxCommandTest`,
  `tests/Stack/MailboxCommandTest`.
- **Limits of the evidence:** Protocol and limits of the probe are tested with scripted channels and a fake clock; the DNS
  adapter with the real library against a DNS server on `127.0.0.1`. The real connect path to public mail hosts and real
  DNS answers are not tested, by design (no traffic to real servers; the stack has no egress). The script
  is tested with a fake DOM and a virtual clock (`node --test`) and was checked once with jsdom; it was not run in a real
  browser. All status elements are `aria-live` regions, so a long search list announces many updates. The first real probe
  happens at the cutover; egress to foreign MX hosts stays open point O-5.
- **Open (O-13):** The old call `php verifymail.php …` is not rebuilt. Whether scripts or cron jobs call it is unknown (section 9).

### 7.5 Umsetzung in #9 (Geräte, IPv4, IPv6, v642)

The matrix rows DEV-01..07, IP6-01..05, V642-01..05 and EXT-03 are covered by PHPUnit tests against the real stack
(`tests/Http/{DeviceOverviewTest,DeviceCrudTest,DeviceMoveTest,AddressTest,V642Test}`, locks in `DeviceWriteTest`, the
restore of `devices`, `ips` and `ip6` in `DeviceRestoreTest`), by unit tests of the input rules (`tests/Device/DeviceRulesTest`)
and by fake-DOM tests of the IPv6 form script (`tests/Js/devices.test.cjs`). Each test logs in as owner, Tech-C or a
foreign member; the matrix ID is in the comment of each test, and since #10 the Test column names the concrete tests (section 7.6).
Writes use only the legacy routines (`insertdevice`, `updatedevice`, `deletedevice`, `insertip6`, `updateip6`, `deleteip6`,
`insertv642`, `updatev642`, `deletev642`) and, as in legacy, direct updates of `devices` and `ip6` for moves and for
the IPv6 rebinding before a device delete. Schema, pools, views and their consumers are unchanged.

- **Rights (A-16):** Owner and Tech-C of the node manage its devices and addresses, for the effective member id (A-3);
  admins have no object rights, only the v642 limit does not apply to them. Lists, forms, confirmation pages and posts
  check the node of the object; a foreign node gives 403, an unknown id 404.
- **Transaction:** Each write runs in one transaction and locks its node first (`NodeAccess::managed(…, lock: true)`), then
  the device row; a move locks source and target in ascending id order and then reloads the row; if it left the source
  in the meantime, the move stops with 409 and locks no other node. A failed check rolls back the whole write, so a
  move with a foreign source or target changes nothing. Pool writes also take an advisory lock (A-19).
- **Device delete (DEV-04):** Bound IPv6 rows move to the node of the device (`id_devices` NULL, `id_nodes` = node)
  before `deletedevice`; the IPv4 address goes back to the pool.
- **Device move (DEV-05, A-15):** `devices.id_nodes` = target, `nodemaster` = false; the IPv4 stays bound; bound IPv6 rows
  keep `id_devices` (they follow the device) with `nodemaster` = false. If `checkIp6Range` mode 0 forbids one of them on
  the target node (e.g. the user block `2a02:61:<hex source>:`), the whole move stops with 409 and nothing changes. **IPv6 move (DEV-06):** only non-v642 rows from
  `2a02:61:0:`; the row leaves its device and hangs on the target node; `checkIp6Range` mode 0 runs with the target node.
- **v642 (V642-01..05):** The form offers up to 5 random free pool addresses; the server accepts only a free v642 pool
  address (422). `updatev642` runs unchanged: with the same IPv4 the device keeps its id; with another IPv4 it is created
  again (new id, `nodemaster` off, the old IPv4 free, both IPv6 derived from the new IPv4). While other IPv6 rows than the
  derived pair hang on the device, an IPv4 change stops with 409 and the data state stays identical (A-5). The form warns
  about the new id. Limit 1 per node (409); an admin who manages the node may go over it.
- **HTTP codes:** 200 success; 422 input error (form with the values and the field errors, also uniqueness and a wrong
  target node); 409 precondition not met (empty pool, IP taken in the meantime, v642 limit, A-5, move of a user block
  address, a bound IPv6 does not fit the target node, entry moved in the meantime); 403 missing right or invalid CSRF token;
  404 unknown id or wrong section (A-14); 502 with `data-status="failed"` for database errors (nothing changed).
- **URLs (A-1, A-20):** `?section=devices|ip6|v642&id_nodes=N` show the same overview. `action=insert|update|delete`
  in all three sections, `move` and `move6` in `devices`. GET shows the form or the confirmation page; writes use
  POST with a CSRF token (`device_*`, `ip6_*`, `v642_*`).
- **Browser script:** `assets/devices.js` proposes the EUI-64 address from the MAC (`2a02:61:0:ff::/64`, bit 0x02 of the
  first byte flipped, `ff:fe` inserted) and the user block `2a02:61:<hex node id>::1`, and shows the device name read-only
  for a `d-` binding. The server checks all values again.
- **Tests per deviation:** A-13: `AddressTest::testChangedAddressIsRejected`, `testOwnerChangesAnAddress`. A-14:
  `DeviceCrudTest::testWrongDeviceIsNotFound`, `DeviceMoveTest::testV642DeviceDoesNotMove`,
  `AddressTest::testV642PairIsNotAnIpv6Entry`, `testInvalidInsertChangesNothing` (`d-4`), `V642Test::testUpdateRejectsTakenAddressesAndMainDevices`.
  A-15: `DeviceMoveTest::testOwnerMovesADeviceWithItsAddresses`, `testBoundAddressOutsideTheTargetRangeStopsTheMove`. A-16: `DeviceMoveTest::testForeignSourceOrTargetChangesNothing`, `DeviceMoveRaceTest`,
  `testBadTargetChangesNothing`, `DeviceCrudTest::testForeignMemberMayNotWrite`, the `testForeignMemberIsDenied` tests in `AddressTest` and `V642Test`, `DeviceOverviewTest::testForeignMemberMayNotSeeTheNode`, `testNoMoveLinksWithOnlyOneManagedNode`. A-17: `DeviceCrudTest::testInvalidInputIsRejected`, `testFullPoolRejectsTheDevice`, `testTechContactCreatesDevicesWithoutMac`, `DeviceRulesTest`,
  `AddressTest::testInvalidInsertChangesNothing`, `V642Test::testOnlyAFreePoolAddressIsTaken`, `testEmptyPool`. A-18:
  `V642Test::testUpdateWithTheSameAddressKeepsTheDevice`. A-19: `DeviceWriteTest`. A-20: `DeviceMoveTest::testOwnerMovesAnIpv6Address`, `DeviceOverviewTest::testOwnerSeesDevicesAndAddressesOfTheNode`.
  A-5: `V642Test::testAddressChangeStopsWithOtherIpv6Addresses`.
- **Limits of the evidence:** The rewrite fixture has no views `f_dns`, `r_dns`, `smokeping` and `smokeping6` (the legacy
  dump has them). DNS and Smokeping are proven only by the columns `dns_forward`, `dns_reverse`, `smokeping` and
  `nodemaster` and by the unchanged link targets in the HTML (EXT-03); the views and their consumers stay open point O-8.
  There is no real-browser run; the script is tested with a fake DOM. No legacy draft dated 22.11.2026 and no portal
  findings file exist in the legacy checkout; only `docs/bestandsaufnahme.md`.

### 7.6 Acceptance in #10

**Reference mechanism.** The Test column of sections 3.1–3.6 and 5 names concrete PHPUnit methods as
`` `ShortClassName::testMethod` `` (short names are unique below `tests/`). In 3.3–3.5 the references after `neg:` are
the negative tests (foreign object or missing right → denied). A script test (`` `name.test.cjs` ``) may be named in
addition, never alone. The table below names the tests that pin the new behaviour of every deviation A-1..A-20.
The guard `tests/Docs/ParityMatrixTest` (suite `docs`, no stack needed, part of `make rewrite-test`) parses this file and
fails if a mandatory row, a negative part or a deviation has no reference, if a referenced class, method or script does
not exist, or if the number of rows (88) or deviations (20) changes. That the referenced tests are green is proven by
the full suite (`make rewrite-test`, which also runs the script tests). The references were chosen over PHPUnit groups so that the matrix stays readable on its own.

Cross-cutting stack tests added in #10:

- `WriteProtectionTest`: every legacy GET-W URL (member delete, node delete/resign/accept/decline/withdraw, device, IPv6
  and v642 delete, move forms, transform) answers 200 with the confirmation form and leaves database, LDAP and mail
  unchanged (A-1); every write without or with a forged CSRF token is 403 without effect; a direct URL to a foreign
  member profile, node, device, IPv6 or v642 object is 403 for GET and for a POST that carries a valid token of the
  same action (token ids are per action, not per object, so the test takes the token from an object the actor may
  change), and database, LDAP and mail stay unchanged. Limit: a plain member never gets the member delete, member
  insert or transform form, so no valid token of these actions exists; for these three rows the POST carries the token
  of the own profile form, and the 403 does not show whether the right check or the token check refused it.
- `LegacyUrlTest`: the kept legacy read URLs open; VoIP, SIP, MeetMe, phonebook, unknown sections and actions,
  `verifymail.php` and `sendactivatemail.php` are 404 (A-6, EXCL-01..03).
- `BrowserLoginTest` pins the legacy headers byte-exact: `X-Login-OK: User=<nick>; Id=<id>` on success
  (`testBrowserLoginRotatesSessionAndRecordsSuccessfulLogin`) and `X-Login-Failed` on every rejection
  (`testInvalidCredentialsDoNotCreateIdentityOrRecordLogin`, `testMultipleLdapMatchesAreRejected`).
- The mailbox status fragment (7.4, Display) is placed on the home page, the profile form (update and insert) and every
  row of the member search; `MailboxStatusPagesTest` proves all four placements (MAIL-05).

| Nr. | Test |
|---|---|
| A-1 | `WriteProtectionTest::testLegacyGetWriteOnlyShowsAConfirmation`, `WriteProtectionTest::testEveryWriteNeedsAValidToken`, `WriteProtectionTest::testLegacyGetOfPostOnlyEndpointsIsRejected`, `BrowserLoginTest::testOnlyPostWithCsrfLogsOut`, `NodeCrudTest::testWritesNeedPostAndAValidToken` |
| A-2 | `NodeHandoverTest::testOnlyTheAddressedMemberAcceptsOrDeclines`, `NodeHandoverTest::testOnlyTheOwnerProposesOrWithdraws` |
| A-3 | `ImpersonationTest::testAdminKeepsAdminPowersAndDoesNotInheritTargetRoles`, `NodeOverviewTest::testImpersonatingAdminSeesTheNodesOfThatMember`, `MemberProfileTest::testImpersonatingAdminDoesNotGetRoleGroupsOfTheTarget` |
| A-4 | `MemberSearchTest::testInvalidGroupListIsRejectedAndNeverReachesTheSessionOrSql`, `MemberSearchTest::testSearchTermIsBoundAsParameter` |
| A-5 | `V642Test::testAddressChangeStopsWithOtherIpv6Addresses` |
| A-6 | `LegacyUrlTest::testKeptLegacyReadUrlOpens`, `LegacyUrlTest::testOtherLegacyUrlIsNotFound`, `MailboxStatusTest::testLegacyPathIsGone` |
| A-7 | `MemberAccountsFailureTest::testCreateWithFailingIdAssignmentIsPartialAndSendsNoMail`, `MemberAccountsFailureTest::testCreateWithFailingInsertLeavesTheLdapAccountAndSaysSo`, `MemberAccountsFailureTest::testUpdateWithFailingStoreAfterDirectoryChangeIsPartial`, `MemberAccountsFailureTest::testDeleteWithFailingStoreAfterLdapRemovalIsPartial` |
| A-8 | `MailboxStatusTest::testOtherMethodsGetStatus405`, `MailboxStatusTest::testInvalidOrMissingCsrfTokenGetsStatus403WithoutProbe`, `MailboxStatusTest::testNoParameterForcesANewProbe`, `MailboxStatusTest::testAnswerIsNotCacheable` |
| A-9 | `MailboxStatusTest::testFormatFailureIsCode000AndNeverStored`, `MailboxStatusTest::testPlusSignInTheAddressSurvives`, `MailboxAddressTest::testRejectsEverythingThatIsNotAPlainMailbox`, `MailboxCheckerTest::testFormatFailureIsAnsweredFirstAndNeverStored` |
| A-10 | `SmtpRecipientProbeTest::testConnectorOnlyReceivesIpLiterals`, `SmtpRecipientProbeTest::testConnectAttemptsAreCappedAtSix`, `SmtpRecipientProbeTest::testSlowDripRunsIntoTheTotalDeadline`, `PublicNetworkGuardTest::testFirstAndLastAddressOfEveryDeniedBlockAreRefused`, `PublicNetworkGuardTest::testIpv6OutsideGlobalUnicastIsRefused` |
| A-11 | `MailboxStatusPagesTest::testHomePageEscapesAnAddressWithMarkup`, `mailbox-status.test.cjs` |
| A-12 | `VerifyMailboxCommandTest::testTheDialogueGoesVerbatimToStderrWhenDebugIsOne`, `VerifyMailboxCommandTest::testMissingAddressIsAUsageError`, `VerifyMailboxCommandTest::testOnlyTheDigitOneTurnsDebugOn` |
| A-13 | `AddressTest::testChangedAddressIsRejected` |
| A-14 | `DeviceCrudTest::testWrongDeviceIsNotFound`, `DeviceMoveTest::testV642DeviceDoesNotMove`, `AddressTest::testV642PairIsNotAnIpv6Entry`, `V642Test::testUpdateRejectsTakenAddressesAndMainDevices` |
| A-15 | `DeviceMoveTest::testOwnerMovesADeviceWithItsAddresses`, `DeviceMoveTest::testBoundAddressOutsideTheTargetRangeStopsTheMove` |
| A-16 | `DeviceMoveTest::testForeignSourceOrTargetChangesNothing`, `DeviceOverviewTest::testNoMoveLinksWithOnlyOneManagedNode`, `DeviceCrudTest::testForeignMemberMayNotWrite`, `WriteProtectionTest::testDirectUrlOfAForeignObjectIsDenied` |
| A-17 | `DeviceCrudTest::testInvalidInputIsRejected`, `DeviceRulesTest::testMacIsNormalisedAndEmptyBecomesNull`, `AddressTest::testInvalidInsertChangesNothing` |
| A-18 | `V642Test::testUpdateWithTheSameAddressKeepsTheDevice` |
| A-19 | `DeviceWriteTest::testWritesLockTheNodeFirst` |
| A-20 | `DeviceMoveTest::testOwnerMovesAnIpv6Address`, `DeviceOverviewTest::testOwnerSeesDevicesAndAddressesOfTheNode`, `WriteProtectionTest::testEveryWriteNeedsAValidToken` |

**Status.** Every mandatory row and every deviation is backed by the named tests above; all deviations A-1..A-20 are
deliberate and are released as changed behaviour, not as parity. The following points are **open** and are **not**
passed by this acceptance; the release text names each of them:

Excluded from the rewrite (section 6, no test, the legacy URLs give 404):

- PAR-EXCL-01: internal VoIP, SIP and MeetMe pages (`section=voip`, `voip_sip`, `meetme`) and their writes.
- PAR-EXCL-02: internal phonebook (`section=phonebook`); the menu keeps the external link.
- PAR-EXCL-03: reminder CLI `sendactivatemail.php` and `classes/mailtemp`; not shipped.

Open operator points (section 9; a blocker must be answered before #11 goes to production):

- O-1 (blocker): external callers that read `X-Login-OK` without a browser session (PAR-AUTH-12 not built).
- O-2 (blocker): production LDAP product, TLS and ACLs of the service account.
- O-3 (blocker): effective base path (`/frontend/` or `/wien/`) and reverse-proxy contract.
- O-4: does `sendactivatemail.php`/`mailtemp` still run from cron (EXCL-03)?
- O-5 (blocker): MTA/relay, sender address and egress on port 25/587 for reset mails and the mailbox probe.
- O-6: VoIP, MeetMe and SIP objects in production and their users (EXCL-01/02).
- O-7: who sets the LDAP ids outside the legacy PHP (the rewrite writes them).
- O-8 (blocker): real database grants, consumers of the views `f_dns`, `r_dns`, `smokeping`, `smokeping6`, cron
  `update_lastseen`.
- O-9: does the superuser role exist in production, and who holds it?
- O-10 (blocker): rollback state of database and LDAP writes after the cutover.
- O-11: which further legacy read URLs and mail links must stay (A-6; the kept list is pinned by `LegacyUrlTest`).
- O-12: should a handover proposal keep showing name and e-mail of any member?
- O-13: scripts or cron jobs that call `php verifymail.php` (alias for `app:mailbox:verify`).
- O-14 (blocker): can the legacy system stay available until the switch; if not, who runs a maintenance mode
  without writes during the cutover (`deployment.md`, section 4)?
- No rate limit on the password reset (7.2) and on the mailbox probe (7.4).
- Test run against the original schema dump (`REWRITE_SCHEMA_FILE`, see `teststack.md`): not done for #10; the
  #10 tests ran only on the fixture schema. Maintainer step in an environment that is authorised to hold the dump.
- Release evidence of #10: at acceptance time no `v*` tag was pushed, so the link to a green release run, the
  download assets and the released commit id were not recorded. Maintainer step: push the first tag and record them
  in `release.md` (Evidence).
- Deployment of #11 (`deployment.md`): installer, rollback and guide are demonstrated only in the isolated stack
  (`make rewrite-deploy-demo`). The one-time setup of the target server, the first install there and the owner
  approvals of the cutover checklist (`deployment.md`, section 4) are open operator steps.


## 8. Vorhandene Evidenz im Altbestand

`tests/e2e/test-local-web.py` (HTTP gegen den lokalen Docker-Stack, Basis
`http://127.0.0.1:8088/frontend/`, Mailpit auf 8028) ist eine einzelne
Skriptdatei ohne benannte Testfunktionen. Sie belegt, ohne den Rewrite-Test
zu ersetzen:

| Ablauf im Skript | Berührte IDs |
|---|---|
| Login für `testadmin` und `testuser` | AUTH-02 |
| Lesezugriffe auf feste Seitenliste | HOME-*, MEM-*, NODE-01, DEV-01 |
| Mailboxprüfung inkl. Cache | MAIL-01, MAIL-03 |
| Admin legt Mitglied an, LDAP-Login des neuen Mitglieds, Reset mit Mailpit-Mail, Löschung | MEM-02, MEM-11, AUTH-10 |
| `testuser` ändert Profil (Ort) | MEM-05 |
| Node, Gerät, IPv6 anlegen, ändern, löschen | NODE-06–08, DEV-02–04, IP6-01–03 |

Lücken der Fixtures (müssen in den Folge-Issues ergänzt werden): kein
Superuser, kein v642-Pool, keine Übergabevorschläge, kein Impersonation-Fall,
keine Negativfälle. (Der Rewrite-Seed schließt diese Lücken; der v642-Pool sind die IPs 4 und 201–220,
`185.194.20.1–21`, siehe teststack.md.) Seed: Rollen Admin (1) und Superuser (2); Mitglieder
`testadmin` (1, Admin) und `testuser` (2); Node 1 (Eigentümer und Tech-C = 2);
Gerät 1; IPv4-Pool 192.0.2.100–110 (`main`); IPv6 `2001:db8::10`. Legacy-
Unit-Tests (`ConvertUtilsTest`, `DatabaseUtilsTest`, `FormsTest`) decken
Hilfsfunktionen, keine Abläufe.

## 9. Offene Betriebsfakten und Cutover-Punkte

Diese Punkte sind **nicht geraten**, sondern müssen vom Betrieb bestätigt
werden. Wo „Blocker“ steht, darf #11 nicht ohne Antwort in Produktion gehen.

| Nr. | Frage | Folge | Blocker |
|---|---|---|---|
| O-1 | Welche externen Aufrufer werten `X-Login-OK` ohne Browser-Sitzung aus? | Ob `PAR-AUTH-12` nötig ist | Ja |
| O-2 | Welches LDAP-Produkt, welches TLS-Verfahren und welche ACLs gelten produktiv (Service-Konto: Suche, Passwort ändern, anlegen, löschen, ID setzen)? | Konfiguration #3/#11, Doppel in Tests | Ja |
| O-3 | Effektiver Basispfad (`frontend` vs. `/wien/`) und Reverse-Proxy-Vertrag | Routing, Cookie-Pfad, Mail-Links | Ja |
| O-4 | Läuft `sendactivatemail.php`/`mailtemp` noch (Cron)? | Ob EXCL-03 bleibt; Betrieb vor Abschalten informieren | Nein |
| O-5 | MTA/Relay, Absenderadresse und Egress (Port 25/587 zu fremden MX) für Reset-/Zugangsmails und MAIL-04 | Mailversand und Mailboxprüfung | Ja |
| O-6 | Existieren VoIP-/MeetMe-/SIP-Objekte in Produktion, und wer nutzt sie? | Neubewertung EXCL-01/02 | Nein |
| O-7 | Wer setzt im alten Produktionsablauf die LDAP-IDs (Zuordnung `uidNumber := members.id`)? Im Legacy-PHP `LDAP::assign_member_id` direkt nach `insertmember`; das Portal (portal.funkfeuer.at) lässt `-1` stehen. Zu klären: Ob ein externer Abgleich existiert. Die Neuimplementierung muss die ID schreiben. | MEM-02/03 | Nein |
| O-8 | Reale DB-Grants, Verbraucher der Views (`f_dns`, `r_dns`, `smokeping`, `smokeping6`) und Cron `update_lastseen` | Schema darf nicht verändert werden, Rolle der App-Rechte | Ja |
| O-9 | Existiert die Rolle Superuser produktiv, und wer hält sie? | MEM-07 und Testdaten | Nein |
| O-10 | Rollback-Stand: Datenbank- und LDAP-Schreibzugriffe nach Cutover und Rückweg | #11 | Ja |
| O-11 | Welche alten Lese-URLs und Mail-Links müssen bestehen bleiben (A-6)? | Weiterleitungsliste | Nein |
| O-12 | Soll ein Übergabevorschlag weiterhin Name und E-Mail eines beliebigen Mitglieds anzeigen (`mailto:`-Link, NODE-10/11)? | Erfolgstext der Vorschlagsseite | Nein |
| O-13 | Welche Skripte oder Cronjobs rufen `php verifymail.php …` auf? | Ob ein Alias `verifymail` für `app:mailbox:verify` nachgerüstet wird (MAIL-06, EXT-06, A-12) | Nein |
| O-14 | Can the legacy system stay available until the switch? If not, who runs a maintenance mode without writes during the cutover, and for how long? | Cutover plan of #11 (`deployment.md`, section 4) | Ja |

## 10. Abnahmeregel für #10

Applied in #10; evidence and open points are in section 7.6. `tests/Docs/ParityMatrixTest` checks rules 1 and 2
(references are present and exist); the full suite proves that they are green.

1. Jede Pflicht-/bedingt-Zeile aus 3.1–3.6 und 5 hat einen grünen benannten
   Test; Negativtests für 3.3–3.5 sind enthalten.
2. Jede Abweichung aus Abschnitt 7 hat einen Test, der das **neue** Verhalten
   festschreibt.
3. Zeilen aus Abschnitt 6 haben keinen Test, aber der Release-Text nennt sie.
4. Offene Punkte aus Abschnitt 9 mit „Blocker: Ja“ sind beantwortet und in
   dieser Datei nachgetragen, bevor #11 startet.
   Note (#11): #11 was started and merged with blockers still open. In line with the acceptance of #1
   („Vor einem gesondert freizugebenden Cutover … bestätigt“), the blockers must be answered before the
   cutover to production, not before #11 starts (section 7.6, `deployment.md` section 4).
5. Änderungen an der Matrix erfolgen nur im selben PR wie die zugehörige
   Funktionsänderung.
