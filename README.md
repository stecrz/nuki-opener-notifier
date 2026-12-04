# Nuki Door-Opener Push-Notification-Service

Push aufs iPhone innerhalb weniger Sekunden, sobald am Nuki Opener geklingelt wird.
Kleine PHP-App für den eigenen Webspace. Alles Weitere stellst du in der Weboberfläche ein,
die Kommandozeile brauchst du nicht. Updates gehen per Klick.

```
Weg A:  Klingel → Opener → Nuki-Server ──Webhook──────► deine Subdomain (index.php) ──► Pushover ──► iPhone
Weg B:  Klingel → Opener → Nuki Bridge ──Callback (http)──┘
```

- **Weg A (Nuki Web):** Nuki meldet das Klingeln an eine geheime Webhook-Adresse. Den Nuki-Token gibst du nur
  zum Anlegen, Prüfen oder Entfernen im Formular ein, gespeichert wird er nicht.
- **Weg B (Nuki Bridge):** Die Bridge meldet das Klingeln direkt aus deinem Heimnetz. Das ist nötig, wenn über
  Weg A nichts ankommt, denn bei manchen Openern (z. B. im Dauermodus) liefert Nuki Web nichts. Du richtest es
  einmal im Heim-WLAN ein. Den Token der Bridge schickt dein Browser direkt an die Bridge, der Server sieht ihn nie.
- Auf dem Server liegt **kein Token**. Die App kann keine Tür öffnen und weder bei Nuki noch an der Bridge
  etwas ändern, sie empfängt nur.

## Sicherheit

- **Nuki-Token**: nur drei Rechte, alle lesend bzw. für Mitteilungen; damit lässt sich keine Tür öffnen.
  Er wird nicht gespeichert, danach in Nuki Web löschen.
- **Webhook**: Die Adresse enthält einen zufälligen 160-Bit-Schlüssel. Zusätzlich wird die HMAC-Signatur
  von Nuki geprüft (siehe [Signaturprüfung](#signaturprüfung)).
- **Bridge**: eigene Adresse, ebenfalls mit zufälligem 160-Bit-Schlüssel, aber über http, weil die Bridge kein https
  kann. Wer sie abfängt, kann höchstens falsche Pushes auslösen. Meldungen anderer Geräte an der Bridge
  (z. B. Smart Lock an der Wohnungstür) speichert die App nicht. Der **API-Token der Bridge** steuert alle Geräte an
  der Bridge. Die App speichert ihn nicht: Das Formular unter Weg B schickt ihn aus deinem Browser direkt an die Bridge,
  die Content-Security-Policy erlaubt kein anderes Ziel (siehe [Weg B](#weg-b-nuki-bridge)).
- **Weboberfläche**: nur über HTTPS (die App leitet selbst um und lehnt Formulare über http ab); Passwort als bcrypt-Hash gespeichert. Die Ersteinrichtung braucht
  einen Einrichtungscode, den nur lesen kann, wer Zugriff auf die Dateien des Webspace hat. Nach 5 Fehlversuchen
  ist die IP 15 Minuten gesperrt. Dazu CSRF-Schutz, kein JavaScript und eine strenge Content-Security-Policy.
- **Daten** liegen außerhalb des Web-Ordners. Jede Datendatei beginnt mit `<?php exit; ?>` und gibt im
  Browser nichts preis.
- **Updates** kommen nur aus diesem Repository und nur auf deinen Klick. Schütze dein GitHub-Konto deshalb
  mit Zwei-Faktor-Anmeldung.

## Was ist geheim? (beim Teilen schwärzen)

Im Repository gibt es keine Geheimnisse. Auf dem Webspace stehen sie im Datenordner. Die Oberfläche zeigt
alles Gespeicherte unter **Gespeicherte Daten** im Klartext. Geheimes ist mit **GEHEIM** markiert und standardmäßig
zugeklappt bzw. verdeckt („zeigen“ im Feld deckt es auf).

| Was | Wo | Erzeugt von |
|---|---|---|
| Webhook-Adresse `…/index.php?hook=…` (`webhook_key`) | `config.php`, Status → „Webhook-Adresse“ | App, bei der Einrichtung |
| Bridge-Adresse `http://…/index.php?bridge=…` (`bridge_key`) | `config.php`, Weg B → „Weitere Einstellungen“ | App |
| `nuki_secret` (Signatur) | `config.php` | App (oder Nuki) |
| `session_key` (Login-Cookies) | `config.php` | App |
| Pushover User Key + API Token | `config.php` | dir, auf pushover.net |
| Passwort-Hash | `password.php` | aus deinem Passwort |
| Einrichtungscode | `setup-code.php`, nur bis zur Einrichtung | App |
| Nuki-API-Token | nirgends gespeichert | dir, in Nuki Web |
| API-Token der Bridge | nirgends gespeichert; das Formular unter Weg B schickt ihn direkt an die Bridge | Nuki-App (bei der HTTP-API) |

In `config.php` steht alles Geheime im Block `"secrets"`. `"settings"`, `"nuki"` und `"bridge"` sind unkritisch.

## Ordner

```
<Web-Ordner der Subdomain>/           ← Inhalt dieses Repos
├── index.php                         einziger öffentlicher Einstiegspunkt (Webhook + Oberfläche)
├── .htaccess                         sperrt alles außer index.php
├── app/                              Programmcode: core, webhook, pushover, nuki, auth, ui, docs, update
└── data/                             nur Notlösung (siehe unten), sonst leer

<Webspace>/private/nuki-opener-notifier/   ← Datenordner, legt die App selbst an
├── config.php      Einstellungen + Schlüssel (Block "secrets" = GEHEIM)
├── password.php    Passwort-Hash
├── events.php      Protokoll der Klingel-Meldungen
├── backup.zip      App-Version vor dem letzten Update (nur Programmcode)
└── README.txt      erklärt die übrigen Dateien
```

`<Webspace>` ist die oberste Ebene, die du im Dateimanager oder per FTP siehst, oberhalb der Web-Ordner
(je nach Anbieter neben `httpdocs` oder `public_html`). Kann die App dort nicht schreiben, nimmt sie `data/`
im App-Ordner (gesperrt per `.htaccess`); der Status zeigt das dann als Warnung an.

## Einrichtung (einmalig, etwa 15 Minuten)

Voraussetzungen: Webspace mit PHP 8.1 oder neuer und HTTPS. Für Updates per Klick zusätzlich die
PHP-Erweiterung `zip` (meist vorhanden).

1. **Pushover**: App aufs iPhone (einmalig 4,99 €), Konto auf <https://pushover.net>. Den **User Key**
   (oben rechts) notieren. Unter „Create an Application/API Token“ eine App „Haustür“ anlegen und den
   **API Token** notieren.
2. **Subdomain** in der Verwaltung deines Webspace anlegen, z. B. `klingel.deine-domain.de`. Ein
   HTTPS-Zertifikat aktivieren (z. B. Let's Encrypt) und PHP 8.1 oder neuer wählen. Eine Weiterleitung von HTTP
   auf HTTPS **nicht** einschalten: Die App leitet die Oberfläche selbst um, und für [Weg B](#weg-b-nuki-bridge)
   muss die Bridge-Adresse über http erreichbar sein.
3. **Dateien hochladen**: auf GitHub *Code → Download ZIP*. Im Dateimanager (oder per FTP) in den Web-Ordner
   der Subdomain hochladen und entpacken. Dann den Inhalt von `nuki-opener-notifier-main/` eine Ebene höher
   schieben: `index.php` muss direkt im Web-Ordner liegen.
4. **`https://klingel.deine-domain.de` öffnen.** Den Einrichtungscode findest du im Dateimanager in
   `private/nuki-opener-notifier/setup-code.php` (der Pfad steht auch auf der Seite). Dann ein Passwort
   festlegen, am besten vom Passwort-Manager erzeugt.
5. **Pushover-Zugang** eintragen, auf „Prüfen & speichern“ klicken, dann neben dem Klingelton auf „Test“.
6. **Nuki verbinden**: In Nuki Web (<https://web.nuki.io>) unter *API* einen API-Token erzeugen, **nur** mit
   „Geräte anzeigen“, „Protokoll ansehen und Benachrichtigungen erhalten“ und „Mitteilungen anzeigen und verwalten“
   (den OAuth2-API-Key brauchst du nicht). Den Token in der Oberfläche einfügen und „Webhook anlegen“ klicken.
   Das Häkchen „auch Öffnen melden“ gesetzt lassen (siehe [Dauermodus](#dauermodus--ring-to-open)).
7. **Klingeln.** Der Push kommt; im Protokoll steht, wie lange es vom Klingeln bis zum Server gedauert hat.
   Kommt nichts: „Nur prüfen“ zeigt unten einen Befund. Liefert Nuki Web nichts, richte
   [Weg B](#weg-b-nuki-bridge) ein.
8. **Token in Nuki Web löschen**, sobald der Push zuverlässig kommt. Danach noch einmal klingeln. Kommt dann
   nichts mehr, hängt der Webhook bei Nuki doch am Token: neuen Token anlegen, Webhook neu anlegen und den
   Token behalten (er kann keine Tür öffnen).

## Updates

**Per Klick:** In der Oberfläche unter *Update* auf „Nach Updates suchen“, dann „Jetzt aktualisieren“.
Die App lädt die neueste Version von GitHub und ersetzt ihre Dateien. Die laufende Version wird vorher
gesichert; „Vorherige Version wiederherstellen“ spielt sie zurück. Das geht, solange das Repository
öffentlich ist. Für einen eigenen Fork `UPDATE_REPO` in `app/update.php` anpassen.

**Von Hand** (falls der Klick nicht geht, z. B. ohne Schreibrechte oder ohne `zip`): auf GitHub
*Code → Download ZIP*. Im Web-Ordner die alten App-Dateien löschen (`index.php`, `app/`, `README.md` usw.),
die ZIP-Datei hochladen, entpacken und den Inhalt von `nuki-opener-notifier-main/` eine Ebene höher schieben.

Einstellungen, Passwort und Webhook bleiben in beiden Fällen erhalten, weil sie im Datenordner außerhalb
des App-Ordners liegen. Nur wenn der Status meldet „Datenordner liegt im App-Ordner“, beim Update von Hand
`data/` nicht löschen.

## Push beim Klingeln: Aus, Normal, Wichtig

Ganz oben in der Oberfläche, ein Tipp genügt:

| Stufe | Was passiert |
|---|---|
| 🔕 Aus | kein Push, das Klingeln steht nur im Protokoll („pausiert“) |
| 🔔 Normal | Push mit Ton (Pushover-Priorität 0) |
| 📣 Wichtig | laut, auch bei Stummschalter und Fokus (Priorität 1 als Critical Alert) |

Einmal am iPhone einstellen:

- Für „Wichtig“: in der Pushover-App unter Einstellungen „Critical Alerts“ für **High Priority** einschalten. iOS fragt
  einmal nach der Erlaubnis. Ohne das kommt „Wichtig“ als normaler Push mit Ton.
- Vorlesen über AirPods ist eine Apple-Einstellung: iPhone-Einstellungen → Mitteilungen → „Mitteilungen ankündigen“,
  dort Pushover einschalten. Das gilt unabhängig von der Stufe.

Tipp: Die Oberfläche als Lesezeichen oder auf dem Home-Bildschirm ablegen (Safari → Teilen → „Zum Home-Bildschirm“).
Die Anmeldung hält 30 Tage.

## Einstellungen

| Einstellung | Standard | Bedeutung |
|---|---|---|
| Klingelton | `bike` | dezente Fahrradklingel, klingt anders als die iOS-Töne. Eigene Töne (z. B. Ding-Dong) unter pushover.net hochladen, sie erscheinen dann in der Auswahl. „Test“ daneben schickt einen Test-Push mit den Werten im Formular; gespeichert wird erst mit „Speichern“, bis zum Neuladen bleibt die Auswahl stehen. |
| Gültigkeit | 10 min | nicht zugestellte Pushes verfallen danach |
| Entprellen | 15 s | weiteres Klingeln innerhalb dieser Zeit löst keinen neuen Push aus |
| Signaturprüfung | automatisch | nur Weg A, siehe unten |

### Signaturprüfung

Nuki kann jede Meldung mit dem gemeinsamen Secret unterschreiben (HMAC-SHA256), so lässt sich eine gefälschte
Meldung erkennen. Ob Nuki das bei dieser Art Webhook (Mitteilung, `os: 2`) tut, ist nicht dokumentiert.
**„Automatisch“** (empfohlen) lehnt unsignierte Meldungen ab, sobald einmal eine echte, korrekt unterschriebene
ankam. Bis dahin schützt der geheime Schlüssel in der Adresse. **„Immer“** würde ohne Signatur jede Meldung
ablehnen, dann kämen gar keine Pushes. Eine Fälschung könnte ohnehin nur einen falschen Push auslösen, keine Tür
öffnen.

### Dauermodus / Ring to Open

Im Dauermodus oder bei aktivem Ring to Open meldet der Opener ein Klingeln intern als **Öffnen**. Die
Klingel-Mitteilung von Nuki kommt dann offenbar nicht (daher funktionieren auch die Klingel-Pushes der
Nuki-App nicht). Deshalb meldet die App standardmäßig auch „Öffnen“. Folgen ein Klingeln und ein Öffnen kurz
aufeinander, gibt es dank Entprellen nur einen Push. Nachteil: Öffnest du selbst per App, kommt ebenfalls ein
Push.

## Weg B: Nuki Bridge

Die Nuki Bridge (das Gerät in der Steckdose) meldet jede Zustandsänderung ihrer Geräte an eine Adresse, die man ihr
einmal nennt (ein „Callback“). Das ist schneller und zuverlässiger als der Nuki-Webhook. Die Oberfläche führt unter
*Weg B* Schritt für Schritt durch und zeigt immer nur, was gerade dran ist:

1. **HTTP-API einschalten:** Nuki-App → *Geräte verwalten* → unter *Zubehör* „Bridge“ → *Bridge verwalten* → auf
   **Bridge** tippen (das mittlere Symbol) → „HTTP-API“ einschalten. Dort stehen auch IP-Adresse, Port und API-Token.
   Danach die Bridge-Einstellungen verlassen: Solange sie offen sind, blinkt die Bridge und antwortet nicht.
2. **IP-Adresse und Port** eintragen, „Speichern und prüfen“. Die App prüft dabei, ob sie über http erreichbar ist
   (die Bridge kann kein https und folgt keiner Weiterleitung). Leitet dein Webspace auf https um, zeigt sie, wie du
   das abschaltest. Die Oberfläche selbst bleibt trotzdem nur über https erreichbar.
3. **Eintragen:** Im Heim-WLAN den **API-Token** einmal ins Feld schreiben, „Eintragen“. Die Bridge antwortet in einem
   kleinen Fenster, kurz danach zeigt es die aktuelle Liste. Zum Bestätigen in der Nuki-App den Dauermodus kurz aus-
   und wieder einschalten: Sobald sich die Bridge meldet, zeigt die App „✓ Eingetragen“.
4. **Klingeln.** Kommt der Push, steht unter *Weg B* „Läuft“.

„Liste anzeigen“ zeigt die bis zu 3 Adressen, an die die Bridge meldet, jede mit Nummer (id). „Eintrag entfernen,
Nr.“ löscht eine. Das geht nur **im selben WLAN wie die Bridge**. Am Router (z. B. Fritzbox) ist nichts zu tun.

**Warum ein kleines Fenster?** Die Oberfläche kommt über https aus dem Internet, die Bridge antwortet nur über http im
Heimnetz und gibt ihre Antworten nicht für andere Seiten frei (keine CORS-Header). Der Browser lässt die Seite die
Antwort deshalb nicht lesen. Ob das Eintragen geklappt hat, erkennt die App stattdessen an der ersten Meldung der Bridge.

**Warum speichert die App den Token nicht?** Er steuert alle Geräte an der Bridge, auch ein Schloss an der
Wohnungstür. Der Server erreicht die Bridge ohnehin nicht, nur dein Browser zu Hause. Deshalb geht der Token direkt
aus dem Browser an die Bridge (`http://<IP>:<Port>/callback/…`), am Server kommt er nie an.

Wichtig:

- Die HTTP-API muss für die Meldungen eingeschaltet bleiben. Wer in deinem Heimnetz den Token kennt, kann die
  Geräte an der Bridge steuern. Der Token steht nach dem Eintragen im Browserverlauf (als Teil der Adresse). Behandle
  ihn deshalb wie ein Passwort, und Gäste gehören ins Gäste-WLAN.
- **Im Dauermodus** meldet die Bridge zuerst das Öffnen, die eigentliche Klingel-Meldung kommt 1–3 s später.
  Deshalb pusht die App standardmäßig schon beim Öffnen („Weitere Einstellungen“ → „Push schon beim Öffnen im
  Dauermodus“). Pusht damit auch dein Öffnen per App, dort abschalten.
- Zeigt das Protokoll „Bridge · ohne Schlüssel“, lässt die Bridge den Teil der Adresse nach `?` weg. Dann unter
  *Weg B* → „Weitere Einstellungen“ „Adresse ohne ?“ ankreuzen (`index.php/bridge/…`), speichern, neu eintragen und
  den alten Eintrag entfernen.
- Meldungen der Bridge zu anderen Geräten speichert die App nicht, sie zählt sie nur. Zustandsänderungen des
  Openers, die kein Klingeln sind, stehen als „ignoriert“ im Protokoll.
- Weg A und Weg B können parallel laufen, doppelte Pushes verhindert das Entprellen. Funktioniert Weg B, kann
  der Nuki-Webhook weg.

## Zugriffe bei Nuki verwalten

- **API-Tokens** siehst und löschst du in Nuki Web unter *API*. Die App speichert keinen.
- **Push-Ziele** (Webhooks und die iPhones/Android-Geräte der Nuki-App) hängen am Nuki-Konto, nicht am Token.
  Einen Token zu löschen stoppt also keinen Webhook. Nuki Web und die Nuki-App zeigen sie nicht an, sichtbar
  sind sie nur über die API. Deshalb listet „Nur prüfen“ alle mit voller Adresse und einer Einschätzung auf
  („behalten“ / „kann weg“); „Bei Nuki löschen“ entfernt einzelne. Das Ergebnis der letzten Prüfung bleibt
  sichtbar, gespeichert wird dafür nur das Ergebnis, nie der Token.
- Jede Installation und jeder Reset der Nuki-App legt einen neuen Eintrag an; alte bleiben liegen. Einträge
  ohne Ereignisse oder mit Status „init“ bekommen nichts und können weg.
- „Webhook anlegen“ löscht den bisherigen Webhook dieser Installation, sobald der neue steht. Auch nach
  vielen Wiederholungen gibt es pro Installation nur einen.

## Fehlersuche

| Problem | Lösung |
|---|---|
| Kein Push beim Klingeln, Test-Push geht | Token eintragen → *Nur prüfen*. Unten steht ein Befund: kein Webhook bzw. FEHLGESCHLAGEN → „Webhook anlegen“. „Nichts angekommen“ → mit „auch Öffnen melden“ neu anlegen und die Haustür einmal per Nuki-App öffnen. Kommt auch das nicht an, liefert Nuki Web an diesen Webhook nichts → [Weg B](#weg-b-nuki-bridge). |
| Weg B: kein „Bridge“-Eintrag im Protokoll | Unter *Weg B* „Speichern und prüfen“ (Weiterleitung auf https?). Mit „Liste anzeigen“ prüfen, ob die App eingetragen ist. Zählt *Weg B* Meldungen anderer Geräte, erreicht die Bridge die App. Dann fehlt nur die Klingel-Meldung des Openers (Firmware von Bridge und Opener in der Nuki-App aktualisieren). |
| Weg B: Eintragen bei der Bridge lädt ewig, Bridge blinkt | Die Nuki-App ist noch in den Bridge-Einstellungen (Einrichtungsmodus) → verlassen, dann erneut. Sonst eine Minute warten und „Liste anzeigen“. Hängt auch das, die Bridge kurz vom Strom nehmen. |
| Weg B: Protokoll zeigt „Bridge · ohne Schlüssel“ | Die Bridge lässt den Teil nach `?` weg → „Adresse ohne ?“ ankreuzen, neu eintragen, alten Eintrag entfernen. |
| Weg B meldet Weiterleitung auf https | In der Verwaltung deines Webspace die Weiterleitung von HTTP auf HTTPS für diese Domain abschalten, dann „Erneut prüfen“. |
| Weg B: „Fenster blockiert“ | Pop-ups für die Seite im Browser erlauben. |
| Protokoll zeigt „falsche Adresse“ | Jemand (meist Nuki mit einem alten Webhook) ruft eine veraltete Adresse auf → „Webhook anlegen“ erneuert sie, alte Einträge unter „Nur prüfen“ löschen. |
| Protokoll zeigt „Pushover fehlt“ oder „Push-Fehler“ | Pushover-Zugang neu eintragen, „Test-Push“ senden. |
| „abgelehnt (Signatur)“ | Webhook mit Häkchen „neue Webhook-Adresse + neues Secret“ neu anlegen. |
| „bis Server“ dauert lange | Bei Weg A entsteht die Verzögerung bei Nuki. Weg B ist meist schneller. |
| „Webhook entfernen“ geht nicht | Jede Nuki-Aktion braucht den Token im Feld (er wird nicht gespeichert). |
| Update per Klick schlägt fehl | Die Meldung nennt den Grund (Repository privat, keine Schreibrechte, `zip` fehlt, GitHub-Limit). Sonst von Hand aktualisieren, siehe [Updates](#updates). |
| Passwort vergessen | Im Dateimanager `private/nuki-opener-notifier/password.php` löschen und die Seite neu laden; mit neuem Einrichtungscode ein neues Passwort setzen. Alles andere bleibt. |
| „Kein beschreibbarer Datenordner“ | Im Dateimanager prüfen, ob die oberste Ebene des Webspace bzw. `data/` im App-Ordner beschreibbar ist. |
| Komplett entfernen | „Webhook entfernen“, an der Bridge den Callback entfernen, dann App-Ordner und Datenordner löschen. |

## Technik

- **Nuki Web API** `PUT /notification` mit `os: 2` (Webhook), nur für den Opener und nur für die
  Ereignisse `ring` und `open`. Dafür braucht es weder Advanced API noch Polling.
- **Nuki Bridge HTTP-API** `/callback/add` (http, max. 3 pro Bridge). Gepusht wird bei `deviceType` 2 (Opener)
  mit `ringactionState: true` (Duplikate über `ringactionTimestamp`), wahlweise auch bei `state` 5/7 im
  Dauermodus (`mode` 3).
- Die App antwortet sofort mit 200 und sendet den Push erst danach (`fastcgi_finish_request`).
  Doppelte Meldungen werden erkannt, Entprellen per Dateisperre. Aufrufe mit falschem Schlüssel landen
  (höchstens 20 pro Stunde) im Protokoll.
- **Update**: GitHub-API (`commits/main`) für den neuesten Stand, Download über `codeload.github.com`.
  Nur App-Dateien mit unbedenklichen Pfaden werden geschrieben, jede erst als Temp-Datei, `index.php` zuletzt.
- PHP ≥ 8.1, keine Datenbank, keine Abhängigkeiten.
- Lokal testen: `NOTIFIER_DATA_DIR=/tmp/nn php -S 127.0.0.1:8090`. Mit `NUKI_API`, `PUSHOVER_API`,
  `NOTIFIER_UPDATE_API` und `NOTIFIER_UPDATE_DOWNLOAD` lassen sich die Dienste auf Test-Server umlenken.

Quellen: [Nuki Web API (Swagger)](https://api.nuki.io) ·
[Scopes](https://docs.nuki.io/guide/authorization/scopes/) ·
[Rate Limits](https://docs.nuki.io/guide/endpoints/rate-limits/) ·
[Webhooks](https://docs.nuki.io/guide/webhooks/) ·
[Signatur](https://docs.nuki.io/guide/webhooks/monitoring/) ·
[Forum: Webhook mit os=2](https://developer.nuki.io/t/unexplained-422-unprocessable-entity-creating-a-notification/19458) ·
[Forum: Klingeln per Bridge-Callback](https://developer.nuki.io/t/webhook-senden-wenn-es-an-der-tur-klingelt/12667) ·
[Bridge HTTP-API](https://developer.nuki.io/page/nuki-bridge-http-api-1-13/4/#heading--callback) ·
[Klingeln im Dauermodus = Öffnen (Nuki Hub)](https://github.com/technyon/nuki_hub/issues/215) ·
[Pushover API](https://pushover.net/api)

## Lizenz

[The Unlicense](LICENSE): gemeinfrei, jede Nutzung erlaubt, ohne Gewähr. Der Code ist überwiegend mit KI
(Claude) erzeugt; ob daran überhaupt ein Urheberrecht entsteht, ist rechtlich offen. Deshalb beansprucht das
Projekt keines. Privates Projekt, kein offizielles Produkt von Nuki oder Pushover; die Namen sind Marken ihrer
Inhaber.
