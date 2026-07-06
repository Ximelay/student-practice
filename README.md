# PracticePortal

Полный учебный продукт по ТЗ: портал управления практикой ПО.

## Что реализовано

- REST API с JSON.
- PostgreSQL 16.
- JWT access token на 24 часа.
- Refresh token на 7 дней с хранением хеша в БД.
- Роли `admin`, `mentor`, `intern`.
- Публичная регистрация создает только практиканта; менторов и админов назначает админ.
- CRUD задач, soft-delete, история изменений.
- Фильтрация, поиск, сортировка и пагинация задач.
- Канбан `new -> assigned -> in_progress -> done`.
- Сдача работ через GitHub-ссылку.
- Проверка работ: `approved`, `rejected`, `on_revision`, оценка 0-100.
- Комментарии и обратная связь.
- Дашборд и график Chart.js.
- Управление пользователями и группами.
- CSV-экспорт задач и пользователей.
- PDF-экспорт списка задач.
- OpenAPI 3.0: `/openapi.yaml`.
- Docker Compose для запуска PHP + PostgreSQL.
- `.env.example` с переменными окружения.

## Запуск на Mac

Нужно скачать и установить Docker Desktop:

```text
https://www.docker.com/products/docker-desktop/
```

Потом открыть Terminal:

```bash
cd /Users/ilabelik/Documents/Codex/2026-05-06/files-mentioned-by-the-user-docx/practice-portal
docker compose up --build
```

Открыть в браузере:

```text
http://localhost:8000
```

## Тестовые аккаунты

| Роль | Email | Пароль |
| --- | --- | --- |
| Админ | admin@example.com | admin12345 |
| Ментор | mentor@example.com | mentor12345 |
| Практикант | intern@example.com | intern12345 |

## API

OpenAPI-документация:

```text
http://localhost:8000/docs/
```

OpenAPI-файл:

```text
http://localhost:8000/openapi.yaml
```

Пример входа:

```bash
curl -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"admin12345"}'
```

После входа использовать `access_token`:

```bash
curl http://localhost:8000/api/tasks \
  -H "Authorization: Bearer ACCESS_TOKEN"
```

## База данных

PostgreSQL доступен на порту `5432`.

```text
host: localhost
database: practice_portal
user: practice_user
password: practice_password
```

Таблицы и тестовые данные создаются автоматически при первом запросе к приложению.
