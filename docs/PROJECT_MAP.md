# gleb.finance — Project Map

> **Read this first, before exploring the codebase.** This file maps every sub-project to *where its code lives* (routes, controllers, models, DB tables, frontend files, specs), so each session doesn't re-discover the repo from scratch.
> Framework / coding conventions live in `AGENTS.md` (auto-generated Laravel Boost guidelines) — not duplicated here.
> **Keep it current:** when you add/rename/move a project or its routes, models, or tables, update this file in the *same commit*. Regenerate raw facts with `bash docs/project-map-facts.sh`.

## How the codebase is organized

- **One** Laravel 13 app, **one** MySQL DB, **one** Fortify auth — shared by all projects.
- Projects are **logical, not physical**: there are no per-project folders. They are separated by naming convention (`Game*` controllers/models, route prefixes such as `/game`, `/admin/game`) and by frontend stack.
- **Two frontend stacks coexist — check which one before editing:**
  - **Inertia + React 19** — `resources/js/pages/*.tsx`. Main site: home, dashboard, settings, standard auth.
  - **Blade (server-rendered)** — `resources/views/**/*.blade.php`. The **game** (`/game`) and **all admin** (`/admin/*`). Don't assume React when touching game/admin.
- Admin is behind middleware `auth` + `admin` (the `admin` gate checks `users.is_admin`).
- Design specs live in `docs/specs/`.

## Data model (game)

| Table | Purpose | Notable columns |
|---|---|---|
| `users` | shared auth | `is_admin`, `email_verified_at` |
| `game_contents` | scenario config, JSON-versioned, one active version | `data` (JSON: `choices[]`, `years[].{ret,rate,infl,ev}`) |
| `game_results` | one row per play | `user_id`, `score_you` / `score_bank` / `score_max`, `ratio`, `composition`, `choices` (JSON `{k,quarter}[]`), `survey_answers` |
| `game_events` | telemetry | `user_id`, event type (`open` / `start` / `finish` / `open_fund` / …) |

Migrations: `database/migrations/2026_06_20_*`.

## Projects

### 1. Site shell (gleb.finance)
- **URLs:** `/` (`home`), `/dashboard` (auth + verified).
- **Frontend (React):** `resources/js/pages/welcome.tsx`, `dashboard.tsx`. Home shows the ФондыКвест card.
- **Routes:** top of `routes/web.php`.

### 2. ФондыКвест — the game (`/game`)
A DCA portfolio quest. **Blade-rendered.**
- **URLs:** `/game` (show), `/game/register`, `/game/login` (own branded RU guest gate); `POST /game/result`, `GET /game/leaderboard`, `POST /game/event`.
- **Controller:** `app/Http/Controllers/GameController.php` — includes `simulate()`, `benchmarks()`, scoring.
- **Models:** `GameContent` (scenario), `GameResult` (plays), `GameEvent` (telemetry).
- **Views:** `resources/views/game.blade.php`, `resources/views/auth/game-{landing,layout,login,register}.blade.php`.
- **Tables:** `game_contents`, `game_results`, `game_events`.
- **Spec:** `docs/specs/2026-06-20-portfolio-dca-design.md`.

### 3. Game admin (`/admin/game`)
Behind `auth` + `admin`. **Blade.**
- **URLs:** `/admin/game` (content), `/admin/game/survey`, `/admin/game/returns` (per-quarter returns-matrix editor). `/admin/game/stats` now **redirects** to `/admin/dashboards/gameresults` (results moved to §4).
- **Controllers:** `app/Http/Controllers/Admin/Game{Content,Survey,Returns}Controller.php`.
- **Views:** `resources/views/admin/game/{content,survey,returns,layout}.blade.php`.

### 4. Reports & dashboards
Behind `auth` + `admin`. **Blade.** Live and data-driven (rebuilt from the static demo).
- **URLs:** `/admin/dashboards/gameresults` (game analytics) and `/admin/dashboards/site` (site KPIs). `/admin` → redirect to `/admin/dashboards/site`; `/admin/game/stats` → redirect to `/admin/dashboards/gameresults`.
- **Controllers:** `Admin\GameResultsDashboardController`, `Admin\SiteDashboardController`.
- **Report builders:** `App\Actions\Game\BuildGameResultsReport` (live game `D` object; **scopes results and events to the active scenario version** — `game_content_id`) and `App\Actions\Admin\BuildSiteReport` (site KPIs: users/verified/admin, registrations/day, active `sessions`, per-project cards).
- **Scenario math:** `App\Support\Game\Scenario` (`simulate` / `benchmarks` / `optimumPerQuarter` / `bestByQuarterReturn`), extracted from `GameController`.
- **Views:** `resources/views/admin/dashboards/{gameresults,site}.blade.php`; shared shell `resources/views/admin/layout.blade.php`. Chart.js is loaded from CDN with SRI; user-supplied strings are escaped client-side.
- **Static demo (design reference, untouched):** `public/reports/gamedemoresults.html` (+ identical `public/reports/gamedemoresults/index.html`) — ~25 Chart.js graphs with data hardcoded in `const D`. The original design target the live dashboard was built from; committed so Forge deploys keep it.
- **Spec:** `docs/specs/2026-06-22-game-dashboard-live-design.md`.

### 5. Auth & settings (Fortify)
- **URLs:** standard Fortify auth; `/settings/profile`, `/settings/security`, `/settings/appearance`.
- **Controllers:** `app/Http/Controllers/Settings/{Profile,Security}Controller.php`.
- **Frontend (React):** `resources/js/pages/auth/*.tsx`, `resources/js/pages/settings/*.tsx`. Note: the **game ships its own Blade auth**, separate from this.

### 6. Штаб — management cockpit (`/shtab`)
Личный командный пункт Глеба: карта «кто чем занят», назначения с историей, Хроника решений. Single-user (admin gate).
- **URLs:** `/shtab` (Inertia SPA: табы Карта / Люди / Хроника); мутации `POST/PUT/PATCH/DELETE /shtab/{assignments,people,objects,metrics}/…` — все с redirect back.
- **Controllers:** `app/Http/Controllers/Shtab/{ShtabController,AssignmentsController,PeopleController,ObjectsController,MetricsController}.php`.
- **Board assembly:** `App\Actions\Shtab\BuildShtabBoard` (reserve / overload / uncovered-days flags). Порог перегруза: `config/shtab.php`.
- **Порядок карточек на Карте:** сортировка выбирается в тулбаре (`MapFilters.sort`): по фокусу (по умолчанию), типу, нагрузке, числу людей, открытым задачам, алфавиту. Считается на клиенте внутри каждого раздела; вручную порядок не задаётся.
- **Models / tables:** `ShtabPerson`→`shtab_people`, `ShtabObject`→`shtab_objects` (products/projects/enablers, `focus_level` 0-2), `ShtabAssignment`→`shtab_assignments` (история через `ended_at`), `ShtabMetric`→`shtab_metrics`, `ShtabEvent`→`shtab_events` (Хроника; пишется транзакционно при каждой мутации), `ShtabTask`→`shtab_tasks` (чек-листы задач территорий, ⭐ ключевая задача).
- **AI digest:** `POST /shtab/ai/{digest,apply}` — свободный текст → операции через Claude (`app/Support/Shtab/{ClaudeDigest,ApplyOperations}.php`, модель из `config/shtab.php`, превью-подтверждение в UI).
- **Frontend: Inertia + React** — `resources/js/pages/shtab/` (index + components + types).
- **Spec:** `docs/specs/2026-08-08-shtab-management-cockpit-design.md` (+ мокап в `docs/specs/assets/`); v1.1: `docs/specs/2026-08-08-shtab-v11-tasks-ai-design.md`.

### 7. Документы (`/admin/docs`)
Читалка markdown-файлов из `docs/` прямо на сайте. Глеб работает на сервере через Claude Code с ноутбука и телефона — файл на диске ему не открыть, ссылку открыть можно. Поэтому **любой длинный артефакт для чтения/согласования кладётся в `docs/` и отдаётся ссылкой**, а не стеной текста в чат.
- **URLs:** `/admin/docs` (список, сгруппирован по подпапке), `/admin/docs/{slug}` (slug = путь внутри `docs/` без `.md`, вложенность через `/`).
- **Controller:** `app/Http/Controllers/Admin/DocsController.php` — рендер через `Str::markdown` (`html_input=strip`), `realpath`-проверка не выпускает за пределы `docs/`.
- **Views:** `resources/views/admin/docs/{index,show}.blade.php`; ссылка в сайдбаре `admin/layout.blade.php`.
- Хранилища нет: источник правды — сами файлы в репозитории, новые документы появляются в списке сразу после `git pull`.

### 8. Интерактивная лекция (`/lecture`)
- **URLs:** `/lecture` — презентация; `/admin/lecture` — ведущий (`auth` + `admin`); `/lecture/join/{code}` — подключение аудитории без регистрации.
- **Архитектура и инфраструктура финансового рынка:** `/lecture/architecture` — презентация; `/admin/lecture/architecture` — ведущий; `POST /admin/lecture/rooms/architecture` — создание комнаты для этой лекции. Общий движок, карта и ссылки QR. Сценарий двух частей по 60 минут в `architecture-scenes.ts`, вопросы в `config/lecture-architecture.php`. Выбор лекции сохраняется в JSON комнаты; последняя комната и позиция кликера хранятся отдельно по лекциям.
- **Институциональный и экосистемный подход:** `/lecture/institutions` — самостоятельная лекция из 17 веб-слайдов по авторскому PDF; `/admin/lecture/institutions` — ведущий. Сценарий, тайминг и отсылки к первой части в `institutions-scenes.ts`, два опроса в `config/lecture-institutions.php`.
- **Платежи, кредит и цифровые экосистемы:** `/lecture/ecosystems` — лекция по темам 5, 6 и 8 и страхованию; `/admin/lecture/ecosystems` — ведущий. Сценарий и источники в `ecosystems-scenes.ts`, интерактивы в `ecosystems-interactions.tsx`, опросы в `config/lecture-ecosystems.php`.
- **API:** `POST /admin/lecture/rooms`, `PATCH /admin/lecture/rooms/{code}`; `GET /lecture/rooms/{code}/state`, `POST /lecture/rooms/{code}/vote`, `GET /lecture/rooms/{code}/qr.svg`.
- **Controller / state:** `LectureController`, `App\Support\LectureRooms`; фиксированные вопросы и срок комнаты в `config/lecture.php`.
- **Storage:** постоянная таблица `lecture_rooms` (код, владелец, состояние с ответами и снимком вопросов, срок эфира, даты). Данные не удаляются по сроку; 12 часов ограничивают только публичный доступ и голосование. File cache `storage/framework/cache/lecture` используется для блокировок и лимитов. `php artisan lecture:archive` переносит сохранившиеся старые файлы, включая просроченные, без перезаписи уже сохранённых комнат. Миграция: `2026_11_16_194154_create_lecture_rooms_table.php`.
- **Voting:** только заданные варианты, один ответ на вопрос с cookie браузера; ответы и пояснения раскрывает ведущий, управление ограничено владельцем комнаты. Закрытие/смена вопроса отменяет устаревшие запросы через revision.
- **Frontend:** Inertia + React — `resources/js/pages/lecture/{index,join}.tsx`; 25 сцен и тайминг 40 минут в `scenes.ts`, интерактивы в `interactions.tsx`, карта Miro и маршруты в `market-{map,data}`. Формат сцены 1920×1080; телефон аудитории получает отдельный адаптивный экран. Светлая палитра Финуслуг/Мосбиржи, логотип автора в `public/media/finuslugi-logo.png`, общий компонент `brand.tsx`.
- **Портрет аудитории:** после обложки идут три опроса — `profession`, `savings_rate`, `financial_level`. Сфера креативных индустрий выбирается из готового списка и показывается агрегированным облаком тегов; доля сбережений и самооценка опыта также собираются без свободного текста. После трёх опросов отдельная сцена `portrait` объединяет сферы, привычки и опыт зала. На весь блок выделено 2,5 минуты. Вопросы открываются сразу при входе на слайд; одно нажатие переводит к следующему, без промежуточных итогов. Вход на сцену `portrait` атомарно закрывает приём и раскрывает все три результата.
- **Clicker:** «Начать лекцию» создаёт или восстанавливает эфир и QR. Стрелки, Page Down/Page Up, пробел и Enter переключают стартовый блок: вопрос 1 → вопрос 2 → вопрос 3 → общий портрет. Остальные квизы сохраняют шаги: вопрос → открыть → закрыть → результаты. Карта и примеры раскрываются последовательно; последний шаг завершает эфир. `presentation.ts` и `use-presentation.ts` (ключ сохранения позиции `lecture-clicker-v4`) управляют последовательностью, подтверждением сервером и повтором неуспешной команды. `PATCH action=present` атомарно выбирает вопрос/фазу и принимает идемпотентный UUID `commandId`.
- **Tests:** `tests/Feature/LectureTest.php`; `node --test tests/Unit/lecture-*.test.mjs` — формула, тайминг, последовательность, задержки/повторы и рендер шагов компонентов.

### 9. Нутрия — Telegram-бот питания
- **Telegram:** при `NUTRITION_TELEGRAM_POLLING=true` команда `nutrition:poll` вызывает `getUpdates` каждые 10 секунд через Laravel Scheduler. Позиция Telegram и задания фиксируются одной транзакцией в БД. Вебхук в этом режиме отключён.
- **Сервер:** `php artisan schedule:run` каждую минуту, обработчик `php artisan queue:work nutrition --timeout=210`. Соединение очереди `nutrition` использует общую БД и срок резервирования 240 секунд. `nutrition:tick` отправляет напоминания о еде в личку. Настройка профиля `meal_reminders_enabled` включает их отдельно от программы.
- **Доступ к API:** `NUTRITION_PROXY_URL` применяется только к HTTP-запросам Telegram и OpenAI, включая загрузку фото и материалов.
- **Дневник фото:** фото проходят через CollectMealPhoto и очередь AnalyzeNutritionMealDraft, уточнения через HandleMealDraft. Включение управляется NUTRITION_PHOTO_DIARY. `nutrition_meal_entries` хранит подтверждённый состав и время, `nutrition_meal_drafts` — черновики, `nutrition_meal_photos` — кадры. Все записи связаны с профилем через приём или черновик. Плановые окна хранятся в `nutrition_meals`.
- **Выбор приёма и ИИ:** MealDraftTarget предлагает приём по окнам и порядку плана. DiaryIntent выбирает действие через Decisions API, DiaryTextComposition и DiaryPhotoAnalysis извлекают состав, EvaluateNutritionMealEntry формулирует обратную связь по подтверждённой версии. [Техническое задание](superpowers/specs/nutria-meal-routing.md).
- **Разговор:** HandleConversation ведёт диалог в рамках профиля, чата и темы, с историей в nutrition_messages и состоянием в nutrition_conversations. HandleConversationPhoto выбирает обсуждение фото или стандартный путь дневника. [Техническое задание](superpowers/specs/nutria-conversations.md).
- **Личные заметки:** HandlePersonalNotes готовит черновики после разговора и по просьбе пользователя. Подтверждение и управление через /notes доступны в личке. nutrition_notes хранит дату, текст и ссылку на разговор.
- **Код:** `app/Console/Commands/NutritionPoll.php`, `app/Jobs/ProcessNutritionUpdate.php`, `app/Actions/Nutrition/`, `app/Support/Nutrition/`, таблицы `nutrition_*`. Админка `/admin/nutrition`, подписанная статистика `/nutrition/s/{profile}`.

## Adding a new project
Append a section under **Projects** using this stub:

```
### N. <Name> (`/<url>`)
- URLs / routes: …
- Controllers: …
- Models / tables: …
- Frontend: Blade or Inertia? which files
- Spec: docs/specs/<date>-<name>-design.md
```

## Refresh
Print raw structural facts (routes, controllers, models, pages, tables), then reconcile this file:

```
bash docs/project-map-facts.sh
```
