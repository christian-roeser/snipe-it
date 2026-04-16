# Printables Feature – Wartung & Installation

Dieses Feature basiert auf PR [#18804](https://github.com/grokability/snipe-it/pull/18804) und wurde mit Sicherheitsfixes (kein `eval()`, XSS-Schutz, konfigurierbare verschlüsselte Felder) auf dem Branch `feature/printables` implementiert.

---

## Neuinstallation auf Linux

Voraussetzungen: PHP 8.2+, MySQL/MariaDB, Apache/Nginx, Composer, Node.js

```bash
# 1. Repo klonen mit Feature-Branch
git clone -b feature/printables https://github.com/christian-roeser/snipe-it.git /var/www/snipe-it
cd /var/www/snipe-it

# 2. Abhängigkeiten installieren
composer install --no-dev --optimize-autoloader
npm install && npm run production

# 3. Konfiguration
cp .env.example .env
php artisan key:generate

# 4. .env anpassen (DB, Mail, URL etc.)
nano .env

# 5. Datenbank einrichten
php artisan migrate --force

# 6. Berechtigungen setzen
chown -R www-data:www-data storage public/uploads
chmod -R 775 storage bootstrap/cache

# 7. Apache/Nginx konfigurieren (DocumentRoot → /var/www/snipe-it/public)
```

---

## Bestehende Installation aktualisieren

```bash
cd /var/www/snipe-it

# 1. Eigenes Repo als Remote hinzufügen (einmalig)
git remote add custom https://github.com/christian-roeser/snipe-it.git

# 2. Feature-Branch holen und auschecken
git fetch custom
git checkout -b feature/printables custom/feature/printables

# 3. Abhängigkeiten & DB aktualisieren
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

---

## Zukünftige Snipe-IT Updates

```bash
cd /var/www/snipe-it

# Upstream (offizielles Snipe-IT) einmalig hinzufügen
git remote add upstream https://github.com/grokability/snipe-it.git

# Neue Version holen
git fetch upstream
git checkout master
git merge upstream/master

# Printables-Branch auf neue Version rebasen
git checkout feature/printables
git rebase master

# Bei Konflikten: betroffene Dateien manuell mergen, dann
# git add <datei> && git rebase --continue

# Abhängigkeiten & DB aktualisieren
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize

# Auf Remote pushen
git push origin feature/printables --force-with-lease
```

### Dateien mit Konfliktpotenzial bei Updates

| Datei | Risiko |
|---|---|
| `routes/web.php`, `routes/web/hardware.php` | Mittel |
| `resources/views/layouts/default.blade.php` | Hoch |
| `resources/views/hardware/view.blade.php` | Mittel |
| `app/Http/Controllers/Assets/AssetsController.php` | Mittel |
| `app/Providers/AuthServiceProvider.php` | Niedrig |

Alle neuen Dateien (Model, Service, Migrations, Views unter `printables/`, Tests) sind konfliktfrei, solange Snipe-IT nicht selbst ein Printables-Feature einbaut.

---

## Geänderte & neue Dateien (Übersicht)

### Neue Dateien
- `app/Models/Printable.php`
- `app/Services/PrintableService.php`
- `app/Services/PrintableTemplateRenderer.php`
- `app/Http/Controllers/PrintablesController.php`
- `app/Http/Requests/SavePrintableRequest.php`
- `app/Policies/PrintablePolicy.php`
- `database/factories/PrintableFactory.php`
- `database/migrations/2026_04_01_000001_create_printables_table.php`
- `database/migrations/2026_04_01_000002_create_category_printable_table.php`
- `database/migrations/2026_04_01_000003_add_show_encrypted_fields_to_printables_table.php`
- `resources/views/printables/*.blade.php`
- `resources/views/blade/button/printable.blade.php`
- `resources/lang/en-US/admin/printables/general.php`
- `resources/lang/en-US/admin/printables/message.php`
- `resources/lang/de-DE/admin/printables/general.php`
- `resources/lang/de-DE/admin/printables/message.php`
- `tests/Feature/Printables/Ui/PrintablesTest.php`
- `tests/Unit/Services/PrintableServiceTest.php`

### Modifizierte Dateien
- `app/Http/Controllers/Assets/AssetsController.php` – `getPrintable()` Methode, Constructor DI
- `app/Http/Controllers/Assets/BulkAssetsController.php` – `printables` case
- `app/Http/Controllers/CategoriesController.php` – Printable-Sync in create/store/edit/update
- `app/Models/Category.php` – `printables()` Relationship
- `app/Providers/AuthServiceProvider.php` – Policy-Registrierung
- `resources/lang/en-US/button.php` – `generate_printable`
- `resources/lang/en-US/general.php` – `printable`, `printables`
- `resources/lang/de-DE/button.php` – `generate_printable`
- `resources/lang/de-DE/general.php` – `printable`, `printables`
- `resources/views/blade/table/bulk-assets.blade.php` – Printable Bulk-Action
- `resources/views/categories/edit.blade.php` – Printable Checkboxen
- `resources/views/hardware/view.blade.php` – Printable Button
- `resources/views/layouts/default.blade.php` – Navigation
- `routes/web.php` – Printables Resource-Route
- `routes/web/hardware.php` – Asset-Printable Route
