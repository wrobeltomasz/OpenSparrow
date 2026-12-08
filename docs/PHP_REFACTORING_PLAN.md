# Plan refaktoryzacji PHP

**Data aktualizacji:** 2026-12-08
**Ostatni commit refaktoryzacji:** `5330f13`

## Zasady nienaruszalne

- PHP 8.4+, PSR-12, bez frameworków i nowych zależności runtime.
- `src/` pozostaje zamrożone. Nowy kod klasowy trafia do `includes/Controller/` lub `includes/Service/`, helpery proceduralne do `includes/`.
- Refaktoryzacja nie może zmieniać funkcjonalności, kontraktów HTTP/HTML/JSON, SQL, komunikatów, uprawnień, CSRF ani kolejności zabezpieczeń.
- Jedno przekształcenie na krok. Wykryty błąd poprawiamy osobno, nie w ramach przenoszenia kodu.
- Przed zmianą niepokrytego zachowania dodajemy testy charakteryzujące. Nie dążymy do sztucznego pokrycia całych plików.
- Po każdej zmianie: `php -l`, PHPCS, PHPStan, pełny PHPUnit; dla ścieżek HTTP także baseline, a dla API odpowiednia weryfikacja lokalna.
- Bez Cypress, Psalm i PHP CS Fixer. Narzędziem formatującym pozostaje PHPCS/PHPCBF.
- Nie normalizujemy EOL w całym repozytorium; PHP ma LF, a lokalne CRLF wynikają z `core.autocrlf=true`.
- Commit i push są wykonywane wyłącznie zgodnie z zasadami repozytorium; agent nigdy nie pushuje.
- Nie commitować bez prośby użytkownika; nie pushować nigdy.
- Nie ruszać `src/`; zachowywać kontrakty HTTP/JSON/SQL/uprawnienia/CSRF i kolejność bramek.

## Stan wyjściowy i obecny

Audyt objął 225 plików produkcyjnych, około 35,5 tys. linii i 780 funkcji/metod. CI już zawierało PHPUnit, lint, PHPCS i PHPStan na PHP 8.4/8.5.

Po zakończonych zmianach:

- PHPUnit: **818 testów, 2013 asercji — OK** (w tym 47 testów integracyjnych, domyślnie skip w CI — uruchamiane lokalnie z `OS_TEST_DATABASE=1`).
- PHPStan: **bez błędów**, baseline zmniejszony do **jednego wpisu** (`includes/automations.php`).
- PHPCS zmienionych plików: **bez błędów** (warningi `LineLength` tolerowane przez CI: `--runtime-set ignore_warnings_on_exit 1`).
- Porównania HTTP potwierdziły brak zmian zachowania.

## Zrealizowane prace

### 1. Audyt i punkt odniesienia — zakończone

- Zmierzono rozmiar, złożoność, typowanie, dokładną duplikację i wywołania funkcji.
- Zmapowano testy behawioralne i strukturalne oraz obszary wymagające baseline.
- Nagrano 648 podstawowych scenariuszy HTTP, a następnie dodano 27 scenariuszy `user_info`.
- Wykazano, że braki typów zwrotów i dokładna duplikacja nie były masowym problemem.

### 2. Pilot na małym fragmencie — zakończone

Commit `f3c34d2`:

- Dodano `App\Service\BooleanCoercer`.
- `ApiConfigValidator::coerceBool()` i `SharedLinkValidator::coercBool()` zostały delegatorami.
- Zachowano istniejącą nazwę `coercBool()` i nietypowe przypadki konwersji.
- Dodano wspólną macierz testów kontraktu.

### 3. Deduplikacja i typowanie — zakończone

Commit `5387628`:

- Dodano `user_info_respond()` w `includes/user_info.php`.
- Usunięto zduplikowaną obsługę `user_info` z Chat, Comments i Owners.
- Dodano dziewięć scenariuszy endpointów, wykonywanych dla trzech ról.

Commit `20a3062`:

- Dodano brakujące typy zwrotów dla `etl_ftp_connect()`, `etl_with_retry()`, `rag_semaphore_acquire()` i `table_ident()`.

### 4. Pierwszy etap podziału dużych jednostek — zakończone

Commit `aa5a9aa`:

- Wydzielono czystą walidację z `includes/admin/users.php` do `includes/admin/user_validation.php`.
- Dodano testy walidacji kontaktów i pól niestandardowych.
- Nowy moduł dodano do `NON_ACTION_MODULES`.

Commit `2a029de`:

- Wydzielono warunki i porównania z `includes/automations.php` do `includes/automation_conditions.php`.
- Dodano testy grup AND/OR, zagnieżdżeń, porównań i zmian rekordu.

Commit `4aaef5c`:

- Wydzielono siedem pomocników z `FilesController` do `App\Service\FileValueHelpers`.
- Dodano testy MIME, typów plików, błędów uploadu, list i UUID.
- `assertFileAccess()`, CSRF i kolejność walidacji pozostały bez zmian.

Commit `8030006`:

- Wydzielono dziewięć czystych funkcji z `includes/rag_helpers.php` do `includes/rag_text_helpers.php`.
- Dodano testy chunkowania, tablic PostgreSQL, widoków i skali dziesiętnej.
- Streaming, semafor, Ollama i operacje bazodanowe pozostały bez zmian.

### 5. Jawne kontrakty zamiast zmiennych otoczenia — zakończone

Zmienne `$action`, `$file`, `$isDemoMode` dziedziczone z zasięgu `public/admin/api.php` zostały zastąpione jawnym kontekstem `AdminApiContext` (`includes/admin/context.php`) we wszystkich 23 modułach akcji `includes/admin/`.

Commity: `7dba32f`, `6c3d3fb`, `dd49006`, `6989733`, `9d178dd`, `abbfb60`, `443cdb2`.

### 6. Testy charakteryzujące przed ryzykownymi podziałami + domknięcie długu strukturalnego — zakończone

Testy charakteryzujące dodane dla wszystkich wymaganych obszarów (commit `faa654d`, `3494794`, `694f18d`):

- **Automatyzacje** — `tests/Service/AutomationActionsTest.php` (czyste: szablony, webhook secret/nagłówki/transient) + `tests/Integration/AutomationActionsTest.php` (UPDATE/INSERT/notify/email/create_record/log_run, deduplikacja, częściowe powodzenie, guard delete→update).
- **RAG** — `tests/Rag/RagThrottleTest.php` + `fixtures/semaphore_probe.php` (semafor przez subprocess) + `tests/Rag/RagOllamaClientTest.php` + `fixtures/ollama_stub.php` (klient non-stream/stream, delty, tokeny, błędy, `Authorization: Bearer`).
- **Menu** — `tests/Support/MenuBuilderTest.php` (`menu_read_json`, `menu_current_page`, `menu_config_from_store` walidacja basename).
- **frontapi_list** — `tests/Service/ListValueTypesTest.php` (`column_type_matches_value`) + `tests/Integration/FrontApiListTest.php` (projekcja, order, filtry, limit, include_total, truncated, legacy filter, unknown column → 400) + 6 nowych scenariuszy `gateway.list_*` w `scripts/baseline/scenarios.php`.
- **Files/owners** — rozszerzony `FileValueHelpersTest` (cap tagów, escaping, błędy uploadu) + `tests/Integration/RecordOwnershipServiceTest.php` (owner/unrestricted/admin/unowned/assign/filterVisibleIds) + `tests/Integration/FilesHttpTest.php` (upload/list/delete przez HTTP) + `tests/Integration/OwnersHttpTest.php` (set/mass_set przez HTTP).
- **ETL** — `tests/Service/EtlEngineTest.php` (czyste: walidacja zapytań, watermark, transient PDO, retry) + `tests/Integration/EtlRunJobTest.php` (pełny `etl_run_job` ze źródłem `pgsql`: dry-run, full_refresh/append/upsert, empty-source skip TRUNCATE, column_map).
- **Crony** — `tests/Integration/CronHttpTest.php` (public/cron.php: brak/zły token → 403 przed pracą DB).
- **Seed demo** — `tests/Integration/DemoHttpTest.php` (bramki + walidacja `demo_install`/`demo_status` przez HTTP admin).

Dodano też harness integracyjny: `tests/Integration/DatabaseTestCase.php` (opt-in przez `OS_TEST_DATABASE=1`, transakcje BEGIN/ROLLBACK).

**Domknięcie długu strukturalnego** (commit `310fcc0`):

- `public/admin/demo/seed.php` — `$action`/`$isDemoMode` z otoczenia → jawna funkcja `demo_seed_dispatch(AdminApiContext $context)` (wzorzec etapu 5).
- `public/admin/api.php` — wywołuje `demo_seed_dispatch($adminApiContext)`.
- `templates/template.php` — `$userRole` z `os_session_get('role', 'viewer')`; `config_get('schema')` → nowy helper `os_schema_table_names()`.
- `includes/page_helpers.php` — nowy helper `os_schema_table_names()`.
- `phpstan-baseline.neon` — usunięte wpisy `$action`, `$isDemoMode`, `$userRole`; został tylko `includes/automations.php`.

### 7. Podziały produkcyjne — zakończone

Commit `d289aa2` (webhook automatyzacji — pierwszy podział):

- Wydzielono helpery webhooka z `includes/automations.php` do nowego `includes/automation_webhook.php`: `auto_webhook_secret()`, `auto_webhook_header_map()`, `auto_webhook_headers()`, `auto_webhook_is_transient()` + stała `AUTO_WEBHOOK_RESERVED_HEADERS` (byte-identyczne).
- `includes/automations.php` zachowuje orkiestrację i akcje DB; `auto_action_webhook` wywołuje przeniesione helpery.

Kolejne podziały (pkt 1 „Do zrobienia”), każdy z pełną weryfikacją i osobnym commitem:

- **FilesController / upload** — `7d6aadd` (walidacja uploadu → `App\Service\FileUploadValidator`) oraz `3ee43d2` (`validateImageTarget`/`assertFileAccess` → `App\Service\FileAccessGuard`; przypięty `AccessScopeEndpointGuardTest` zaktualizowany w tej samej zmianie).
- **Streaming RAG** — `ccdb469` (asemblacja NDJSON/stream → `App\Service\RagStreamWriter`; `tests/Rag/RagStreamWriterTest.php`).
- **`frontapi_list()`** — `b7f7c45` (buildery `build_legacy_filter_clauses`/`build_column_filters_clauses`/`build_search_clause`/`build_order_clauses` w `includes/frontapi/list.php`).
- **`menu_build_items()`** — `80b6927` (buildery per-scope → funkcje w `includes/menu_builder.php`).
- **ETL** — `dded683` (`etl_parse_job`, `etl_validate_target`, `etl_compute_new_watermark`, `etl_resolve_column_pairs`; rozszerzony `tests/Service/EtlEngineTest.php`).
- **Crony** — `79133d4` (`etl_cli_parse_args`, `etl_cli_module_gate` w `includes/etl_cli.php`; `tests/Service/EtlCliTest.php`). CLI prolog i kody wyjścia bez zmian.
- **Seed demo** — `5330f13` (install/uninstall → `public/admin/demo/demo_seed_logic.php`; `seed.php` = cienki dispatcher; `AdminPublicErrorLeakTest` skanuje oba pliki).

## Do zrobienia

### Podziały produkcyjne (pkt 1)

Wszystkie 7 podziałów zrealizowanych — zob. sekcję 7. Każdy z osobnym commitem i pełną weryfikacją (`php -l`, PHPCS, PHPStan, pełny PHPUnit z `OS_TEST_DATABASE=1`, baseline dla ścieżek HTTP).

### Wyłączone z realizacji (decyzja użytkownika)

- **Pkt 7 — martwy kod:** `external_api_stats_purge_expired()` + stała retencji. **Nie realizować** bez osobnej decyzji, czy to zbędna funkcja, czy brakuje wywołania retencji.
- **Pkt 8 — prace niskopriorytetowe:** `strict_types`, value objects, stałe/enumy dla wartości domenowych. **Nie realizować** — tylko przy konkretnej korzyści, nie jako globalna zmiana.

## Kryteria dalszego odbioru

- Brak zmian zachowania potwierdzony testami i baseline dla dotkniętych ścieżek.
- Brak nowych wpisów w baseline PHPStan (ratchet może tylko maleć).
- Brak usuniętych bramek, wpisów rejestrów, inventory i kontraktów API.
- Każdy podział zmniejsza konkretną złożoność lub sprzężenie, a nie tylko liczbę linii.
- Dokument aktualizowany po zakończeniu kolejnego etapu.
