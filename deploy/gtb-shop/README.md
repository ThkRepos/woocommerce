# WooCommerce-Shop mit GTB-Checkout

Ein vollständiger Webshop der erfundenen Beta GmbH. Bestellt wird mit einer Freigabe am GTB-Handy, ohne Adressformular und ohne Kundenkonto. Demonstrator: Die Waren sind erfunden, die Zahlung ist simuliert, es wird nichts geliefert.

WooCommerce und WordPress bleiben unverändert und lassen sich weiter normal aktualisieren. Alles Eigene steckt im Plugin [`plugins/gtb-checkout`](../../plugins/gtb-checkout).

1. Der Shop legt aus dem Warenkorb eine offene Bestellung an und schickt ihren Inhalt signiert an GTB. Die Seite zeigt einen QR-Code.
2. Die Person scannt ihn mit der GTB-App, prüft Shop, Artikel, Betrag und Adresse und gibt frei.
3. Der Shop holt Name und Lieferadresse bei GTB ab, trägt sie in die Bestellung ein und schließt sie ab. Der Browser bekommt davon nur Bestellnummer und Betrag.
4. Ist der Browser schon zu, schließt der Dienst `cron` die Bestellung ab. Antwortet GTB nicht, versucht er es bis zu 24 Stunden lang.

Artikel ab 18 sind erst nach einer Altersfreigabe kaufbar. GTB nennt dabei nur Ja oder Nein, der Shop merkt es sich bis zur nächsten Bestellung, höchstens eine Stunde. Danach nimmt er solche Artikel aus dem Warenkorb und fragt neu.

## Rechnung

Entwurf, abgeschaltet ohne `INVOICE_HOST`. Der Shop übergibt jede freigegebene Bestellung signiert an Rechly, die Rechnungsanwendung des Unternehmens. Rechly schreibt die Rechnung, GTB signiert die PDF und legt sie einmal ab. Die Person und der Shop dürfen sie lesen.

- Der Dienst `cron` übergibt die Bestellung und fragt nach, bis die Rechnung zugestellt oder endgültig abgelehnt ist, höchstens sieben Tage lang. Mehrfaches Übergeben ergibt nur eine Rechnung.
- Rechnungsnummer und Stand stehen in der Verwaltung an der Bestellung. Nach einer Ablehnung startet die Bestellaktion **Rechnung über Rechly und GTB zustellen** einen neuen Versuch.
- Eine Stornierung oder Gutschrift im Shop geht nicht an Rechly.

Einschalten:

1. In Rechly den öffentlichen Schlüssel des Shops zum Konto des Unternehmens eintragen (`GTB_SHOP_ORDERS`, siehe `docs/GTB.md` dort). Der Wert kommt aus `sudo openssl pkey -in gtb/seal-key.pem -pubout -outform DER | base64 -w0 | tr '+/' '-_' | tr -d '='`.
2. `INVOICE_HOST` und `INVOICE_ADDRESS` in `.env` ausfüllen, dann `sudo docker compose up -d`.
3. GTB muss Rechnungen zu einem Kauf annehmen, und das Unternehmen braucht dort ein Rechnungskontingent.

## Voraussetzungen

- Ein Docker-Host mit Compose, etwa 1 GB freiem Arbeitsspeicher und 3 GB Platte. Die Einrichtung lädt WooCommerce von `github.com` und die deutschen Texte von `wordpress.org`.
- GTB mit dem Shop-Checkout nach `demo-shop/SCHNITTSTELLE.md` im GTB-Repository.
- Ein Unternehmen in GTB und ein eigenes GTB-Siegel für genau die Adresse des Shops. Ein Unternehmen kann mehrere Siegel haben.

## Einrichten

Dieses Verzeichnis auf den Docker-Host kopieren und das Plugin als `gtb-checkout` hineinlegen. `env.example` als `.env` ablegen, Modus 0600, und ausfüllen.

**1. Schlüssel für das Siegel.** Der private Teil bleibt auf dem Docker-Host. Lesen darf ihn nur der Webserver, das ist im Container die Nummer 33.

```bash
mkdir gtb
openssl ecparam -name prime256v1 -genkey -noout -out gtb/seal-key.pem
openssl ec -in gtb/seal-key.pem -pubout
sudo chown -R 33:33 gtb && sudo chmod 700 gtb && sudo chmod 600 gtb/seal-key.pem
```

**2. Siegel.** Den ausgegebenen öffentlichen Schlüssel für `seal-request` verwenden, `domain` ist der Name aus `PUBLIC_HOST`. Das Register nennt Siegel-ID, TXT-Eintrag und Prüftext. TXT-Eintrag im DNS anlegen, er bleibt dauerhaft stehen. Den Prüftext signieren:

```bash
printf %s '<Prüftext>' | sudo openssl dgst -sha256 -sign gtb/seal-key.pem | base64 -w0
```

Das Ergebnis ist `keyProof` für `seal-approve`. Danach die Siegel-ID als `GTB_SEAL_ID` eintragen.

**3. Port.** Mit `ss -ltn` prüfen, dass `SHOP_PORT` auf dem Docker-Host frei ist. Sonst veröffentlicht der Proxy den Dienst, der dort schon läuft.

**4. Start und Einrichtung.** Vor dem Proxy-Eintrag, denn ein WordPress ohne Einrichtung nimmt den ersten Besucher als Verwalter an.

```bash
sudo docker compose config --quiet && sudo docker compose up -d --wait
sudo docker compose --profile tools run --rm tools sh /setup/setup.sh
```

Die Einrichtung lässt sich wiederholen. Sie setzt die Einstellungen und Seiten des Shops zurück, vorhandene Artikel und Bestellungen bleiben.

**5. Reverse Proxy.** Ein Proxy-Host für `PUBLIC_HOST` mit Zertifikat und **Force SSL**, Ziel `http`, `LISTEN_ADDRESS`, `SHOP_PORT`. Der Proxy muss `X-Forwarded-Proto` setzen, der Nginx Proxy Manager tut das von selbst. Den Port darf nur der Proxy erreichen.

Die Verwaltung gehört nicht ins Internet. Der Shop lässt Anmeldung und Verwaltung nur für die Adresse `ADMIN_ADDRESS` aus `.env` zu. Er erkennt sie an `X-Forwarded-For`, das der Nginx Proxy Manager von selbst setzt. Nach einer Änderung `sudo docker compose up -d` aufrufen.

Danach von außen, etwa über das Mobilfunknetz, prüfen, dass `/wp-login.php` mit 403 antwortet und der Shop erscheint.

## Betrieb

- **Verwaltung:** `/wp-admin`, Benutzer `shopleitung`, Passwort `ADMIN_PASSWORD`. Die Bestellungen stehen unter **WooCommerce**, **Bestellungen**.
- **Artikel ab 18:** Im Artikel unter **Allgemein** das Feld **Ab 18** ankreuzen.
- **Versand:** Der Preis der Versandart gilt brutto. Ihr Steuersatz folgt den Waren.
- **Sicherung:** Die Volumes `gtb-shop_db` und `gtb-shop_html`, dazu `gtb` und `.env`. Die Datenbank mit `docker compose exec -T db sh -c 'mariadb-dump -ushop -p"$MARIADB_PASSWORD" shop'` sichern.
- **Aktualisieren:** Zuerst sichern. WordPress und WooCommerce in der Verwaltung aktualisieren, `WORDPRESS_VERSION` hebt nur PHP und Apache an. Danach eine Testbestellung machen.
- **Ausfall von GTB:** Der Shop bleibt offen, nur Bestellen und Altersfreigabe melden einen Fehler. Der Warenkorb bleibt erhalten.

## Grenzen

- Die Anzeige am Handy fasst etwa fünf bis sieben verschiedene Artikel. Bei mehr bittet der Shop, die Bestellung aufzuteilen.
- Der Shop verschickt keine Mails, weil er keine Mailadresse bekommt und keinen Mailserver kennt.
- Wer am selben Android-Handy einkauft, auf dem die GTB-App läuft, tippt auf **GTB-App auf diesem Handy öffnen**. Dafür braucht der Checkout-Dienst von GTB den Rückweg (Antwortfeld `appLink`) und das Handy eine App, die den Link kennt. Die App kehrt in den Standardbrowser zurück. Wer in einem anderen Browser begonnen hat, kann das Alter so nicht freigeben, eine Bestellung kommt trotzdem an.
- Geliefert wird nur nach Deutschland. Liegt die freigegebene Adresse woanders, steht die Bestellung auf **In Wartestellung**.

## Test

Der Test startet den Shop in Docker mit einem nachgebildeten GTB und kauft in Chromium ein. Er braucht Node mit Playwright und das Paket `woocommerce.zip` von der Release-Seite von WooCommerce.

```bash
WOOCOMMERCE_ZIP=/pfad/zu/woocommerce.zip test/run.sh
```
