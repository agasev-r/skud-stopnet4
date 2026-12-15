# Развёртывание дашборда СКУД (STOP-Net 4.0) на HestiaCP

## 1. Настройка прав Read-Only на сервере STOP-Net (`10.61.43.243`)

Учётная запись `snadmin` имеет только роль `SNUsers` (видит лишь служебные таблицы пользователей). Чтобы веб-панель могла читать сотрудников и проходы **строго только на чтение**, выполните в **SSMS** на сервере `10.61.43.243` (под Windows-администратором или `sa`):

```sql
CREATE LOGIN skud_reader WITH PASSWORD = 'ЗадайтеСложныйПароль2026!', CHECK_POLICY = OFF;
GO
USE StopNet4;
GO
CREATE USER skud_reader FOR LOGIN skud_reader;
ALTER ROLE db_datareader ADD MEMBER skud_reader;
GO
```

> **Совет по порту SQL Server:** сейчас инстанс `MSSQLSERVER2019` слушает динамический порт `49736`. В **SQL Server Configuration Manager → Протоколы для MSSQLSERVER2019 → TCP/IP → IPAll** можно очистить «Динамические TCP-порты» и указать `TCP-порт = 1433`, затем перезапустить службу SQL Server — тогда порт больше не изменится после перезагрузки. Либо оставьте `port = 0` и `instance_name = MSSQLSERVER2019` (клиент сам определит порт через UDP 1434).

---

## 2. Подготовка PHP на сервере HestiaCP (Ubuntu / Debian)

Установите драйвер MS SQL для PHP (FreeTDS `pdo_dblib`) и расширение `php-zip` (если ещё не установлено):

```bash
apt update
apt install -y php8.3-sybase php8.3-mysql php8.3-zip php8.3-mbstring
systemctl restart php8.3-fpm
```

*(Если на сайте выбрана другая версия PHP, например `8.2`, замените `8.3` на `8.2`.)*

### Настройка FreeTDS для MS SQL Server 2019

Для корректного подключения `pdo_dblib` к SQL Server 2019 рекомендуется явно указать версию протокола TDS `7.4` и кодировку `UTF-8` в `/etc/freetds/freetds.conf` в секции `[global]`:

```ini
[global]
    tds version = 7.4
    client charset = UTF-8
```

После изменения файла перезапустите PHP-FPM:

```bash
systemctl restart php8.3-fpm
```

---

## 3. Создание сайта и базы данных в HestiaCP

1. В HestiaCP создайте домен/поддомен (например `skud.company.local`).
2. Создайте локальную базу **MySQL / MariaDB** (например `admin_skud` с пользователем `admin_skud`).
3. Загрузите файлы проекта `d:\skud\*` в каталог сайта (например `/home/admin/web/skud.company.local/public_html/`).
4. **Важно:** В настройках Web-домена в HestiaCP (или в шаблоне Nginx/Apache) укажите корневой каталог **Document Root** на подпапку `/public` (`.../public_html/public`), чтобы `.env` и `storage/` не были доступны извне.
   * Если используется Nginx + PHP-FPM в HestiaCP, добавьте в custom nginx-конфиг `try_files $uri $uri/ /index.php?$query_string;`.

---

## 4. Настройка `.env` на сервере HestiaCP

Скопируйте `.env.example` в `.env` и заполните параметры MySQL:

```env
APP_NAME="СКУД Табель — STOP-Net 4.0"
APP_ENV=production
APP_TIMEZONE=Europe/Kyiv
APP_KEY=<сгенерируйте через: php -r "echo bin2hex(random_bytes(32));">

DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=admin_skud
DB_USER=admin_skud
DB_PASS=ВашПарольMySQL
DB_CHARSET=utf8mb4
```

При первом открытии сайта таблицы в MySQL создадутся автоматически, а также появятся стартовые графики (`08:00–16:30`, `08:30–17:30`, `2/2`) и пользователь `admin` / `admin123` (обязательно смените пароль после первого входа).

---

## 5. Автоматическая синхронизация по Cron в HestiaCP

Добавьте задание Cron в панели HestiaCP (раз каждые 5 минут):

```bash
*/5 * * * * /usr/bin/php8.3 /home/admin/web/skud.company.local/public_html/deploy/sync-cron.php --days=2 >/dev/null 2>&1
```
