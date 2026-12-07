# Plan refaktoryzacji PHP

**Data aktualizacji:** 2026-12-07  
**Ostatni commit refaktoryzacji:** `8030006`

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

## Stan wyjściowy i obecny

Audyt objął 225 plików produkcyjnych, około 35,5 tys. linii i 780 funkcji/metod. CI już zawierało PHPUnit, lint, PHPCS i PHPStan na PHP 8.4/8.5.

Po zakończonych zmianach:

- PHPUnit: **682 testy, 1696 asercji — OK**.
- PHPStan: **bez błędów**, baseline nie został powiększony.
- PHPCS zmienionych plików: **bez błędów**.
- Porównania HTTP potwierdziły brak zmian zachowania. Jedynymi zaobserwowanymi różnicami były dynamiczne identyfikatory i liczniki cron/powiadomień, niezależne od refaktoryzowanego kodu.

## Zrealizowane prace

### 1. Audyt i punkt odniesienia — zakończone

- Zmierzono rozmiar, złożoność, typowanie, dokładną duplikację i wywołania funkcji.
- Zmapowano testy behawioralne i strukturalne oraz obszary wymagające baseline.
- Nagrano 648 podstawowych scenariuszy HTTP, a następnie dodano 27 scenariuszy `user_info`.
- Wykazano, że braki typów zwrotów i dokładna duplikacja nie są masowym problemem.

### 2. Pilot na małym fragmencie — zakończony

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

### 4. Pierwszy etap podziału dużych jednostek — zakończony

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

## Pozostałe prace

### 5. Jawne kontrakty zamiast zmiennych otoczenia — pilot zakończony, migracja w toku

Główny dług strukturalny to `$action`, `$file` i `$isDemoMode` dziedziczone z zasięgu `public/admin/api.php` przez moduły `includes/admin/`. Ogranicza to możliwość podniesienia PHPStan ponad poziom 2.

Pilot wykonany w bieżącej kopii roboczej, bez commita:

- Dodano `AdminApiContext` z typowanymi polami `action`, `file` i `isDemoMode`.
- `admin_procedures()` otrzymuje jawny kontekst; pozostałe moduły zachowują dotychczasową ścieżkę wykonania.
- Dodano testy kontekstu i ignorowania obcej akcji; usunięto wyłącznie przestarzały wpis PHPStan dla `procedures.php`.
- Wszystkie 114 scenariuszy baseline `adm.` jest identycznych; `list_procedures` zwrócił rzeczywistą procedurę `spw_crm.validate_contact`.

Kolejność dalszych prac:

1. Zinwentaryzować wystąpienia tych zmiennych oraz zależności każdego modułu.
2. Zaprojektować jawny kontekst według wzorca `FrontApiContext`, bez konwertowania modułów admina na frameworkowe klasy.
3. ~~Przepiąć jeden mały moduł wybrany po analizie ryzyka.~~ Zakończone dla `list_procedures`.
4. ~~Zaktualizować testy strukturalne i usunąć wyłącznie przestarzałe wpisy baseline PHPStan.~~ Wykonane w pilocie.
5. Kontynuować moduł po module; po `list_procedures` zmigrowano `health.php`, `dashboard.php`, `overview.php`, `sharing.php`, `api.php`, `migrations.php`, `m2m.php` i `cron.php`.

Osobny, znany dług szablonów:

- `templates/template.php` nadal odczytuje `config_get('schema')` i dziedziczy `$userRole`.
- Logikę należy przenieść do helpera w `includes/`, pozostawiając szablon renderujący.
- Nie zmieniać przypadkowo przypiętych testów inventory i reguł dostępu.

### 6. Dalsze testy przed ryzykownymi podziałami — warunkowe

Nie kontynuować podziału tych obszarów bez dodatkowego pokrycia:

- akcje automatyzacji wykonujące UPDATE/INSERT, webhooki, email i logowanie,
- upload oraz operacje na plikach i ich właścicielach,
- streaming NDJSON, semafor i przetwarzanie odpowiedzi RAG,
- `frontapi_list()`, `menu_build_items()`, ETL, crony i seed demo.

Długie definicje danych, np. `demo_def_crm()`, nie są same w sobie celem refaktoryzacji.

### 7. Decyzja o potencjalnie martwym kodzie — do potwierdzenia

`external_api_stats_purge_expired()` i używana wyłącznie przez nią stała retencji nie mają znalezionych wywołań. Przed usunięciem wymagana jest osobna decyzja, czy funkcja jest zbędna, czy brakuje wywołania retencji. Nie traktować tego jako automatycznego cleanupu.

Pozostałe funkcje bez statycznych wywołań są często callbackami, delegatorami zgodności albo handlerami dynamicznego routera i nie mogą być usuwane na podstawie samego grepa.

### 8. Prace niskopriorytetowe — tylko przy okazji

- `strict_types` i value objects wyłącznie tam, gdzie dają konkretną korzyść; nie jako globalna zmiana.
- Stałe i enumy dla powtarzalnych wartości domenowych, nie dla kluczy JSON i komunikatów zmienianych bez potrzeby.
- Pozostałe podobieństwa konstruktorów i metod `bind()` w `src/` pozostawiać bez wymuszonych abstrakcji.

## Kryteria dalszego odbioru

- Brak zmian zachowania potwierdzony testami i baseline dla dotkniętych ścieżek.
- Brak nowych wpisów w baseline PHPStan.
- Brak usuniętych bramek, wpisów rejestrów, inventory i kontraktów API.
- Każdy podział zmniejsza konkretną złożoność lub sprzężenie, a nie tylko liczbę linii.
- Dokument aktualizowany po zakończeniu kolejnego etapu.
