# Astario

Asta del Fantacalcio Classic di Serie A, sulla tua lega. Costruisce
proiezioni, tiene il tabellone live, ripete aste casuali e simula la
stagione con le regole vere.

Lo stack è **solo PHP**: Laravel 13 serve API e interfaccia. Non servono
Python, Node né npm sul server.

## Licenza

- Software: [MIT](LICENSE)
- Dati di base in `data/raw/`: [CC BY 4.0](DATA_LICENSE.md)

## Requisiti

- PHP 8.3+ con estensioni `intl`, `zip`, `xml`, `mbstring`, `pdo_mysql` (in produzione)
- Composer
- MySQL/MariaDB in produzione (in locale va bene anche SQLite)

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Imposta in `.env` le utenze della lega di default (`APP_OWNER_*` è
l'host e può creare altre leghe; `APP_PARTNER_*` è un membro). Password
di almeno 8 caratteri. In hosting, i dati MySQL:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=astario
DB_USERNAME=...
DB_PASSWORD=...
SESSION_DRIVER=database
```

Poi:

```bash
php artisan migrate --seed
```

Il seeder crea (o aggiorna) i due account, la lega di default
«La nostra lega», il profilo di esempio e, se in `data/raw/` ci sono
già le fonti obbligatorie, il dataset `auction_data.json`. I JSON
generati restano su disco in `data/processed/sala-{id}/`.

## Avvio locale

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Apri http://127.0.0.1:8000 per la home pubblica, poi **Accedi**.
L'app è su `/app`. Ogni campionato ha una lega isolata: profilo,
fonti e asta live non si mischiano. L'host invita i manager da `/admin`.

Al primo accesso i listoni e le statistiche in `data/raw/` sono già
usati. Il `calendario_lega.xlsx` privato resta facoltativo: caricalo
da **Impostazioni** quando vuoi i partecipanti veri e la simulazione
di stagione. Dataset e simulazioni stanno in
`data/processed/sala-{id}/<profile_id>/<season>/`.

Document root in produzione: cartella `public/`. `storage/`,
`data/processed/` e `data/uploads/` devono essere scrivibili.

## Cosa sta nel database

MySQL (o SQLite in locale) tiene:

- utenti, sessioni e appartenenze alle leghe
- pannello host (`/admin`) per leghe e inviti
- profilo di lega salvato (per lega)
- registro attività (per lega)
- snapshot dell'asta live (per lega)

I JSON delle proiezioni restano file.

## Input e profili

`resources/league/default_profile.json` è l'unico profilo pubblico
committato. I profili salvati stanno nella tabella `league_profiles`.

Il repository include gli input di base in `data/raw/`. L'unico file
escluso è `data/raw/calendario_lega.xlsx`, perché identifica la lega.
Va caricato dall'UI.

## CLI

```bash
php artisan advisor:generate --workspace=la-nostra-sala --profile=resources/league/default_profile.json
php artisan advisor:simulate --workspace=la-nostra-sala --profile=resources/league/default_profile.json --iterations=1000 --seed=202627
```

## Verifica

```bash
php artisan test
```

L'interfaccia autenticata è Preact, già compilata in `public/js/` e
`public/css/`. Non serve un passo di build per deployare. Se cambi
`resources/client/` e hai Node in locale:

```bash
bash scripts/build-client.sh
node --test resources/client/profile-client.test.js
```
