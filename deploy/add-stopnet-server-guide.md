# Инструкция: подключение нового предприятия / сервера STOP-Net 4.0

Эта инструкция описывает, как безопасно (строго в режиме чтения `SELECT`) подключить новый сервер СКУД **STOP-Net 4.0**, создать учётную запись в MS SQL Server, выбрать только реальные проходные (КПП) без внутренних дверей и при необходимости разбить сервер на филиалы.

---

## Шаг 1. Создание Read-Only пользователя `skud_reader` в MS SQL Server

Учётная запись `snadmin` в STOP-Net имеет роль `SNUsers` и видит только 5 служебных таблиц, поэтому для чтения сотрудников и проходов нужен отдельный пользователь с ролью **`db_datareader`** (строго чтение, никаких прав записи).

Откройте на сервере STOP-Net **PowerShell от имени Администратора** (`Win + X` → `Windows PowerShell (администратор)`). Задайте надёжный пароль вместо `ЗадайтеСложныйПароль`.

### Вариант А — если знаете пароль `sa`
```powershell
sqlcmd -S '.\MSSQLSERVER2019' -U sa -P 'ПАРОЛЬ_SA' -Q "IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name='skud_reader') CREATE LOGIN [skud_reader] WITH PASSWORD=N'ЗадайтеСложныйПароль', CHECK_POLICY=OFF, DEFAULT_DATABASE=[StopNet4]; ELSE ALTER LOGIN [skud_reader] WITH PASSWORD=N'ЗадайтеСложныйПароль', CHECK_POLICY=OFF;"
sqlcmd -S '.\MSSQLSERVER2019' -U sa -P 'ПАРОЛЬ_SA' -d StopNet4 -Q "IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name='skud_reader') CREATE USER [skud_reader] FOR LOGIN [skud_reader]; ALTER ROLE [db_datareader] ADD MEMBER [skud_reader]; PRINT 'DONE_OK';"
```

### Вариант Б — через Windows-авторизацию `-E` (если ваша учётка в sysadmin SQL)
```powershell
sqlcmd -S '.\MSSQLSERVER2019' -E -Q "IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name='skud_reader') CREATE LOGIN [skud_reader] WITH PASSWORD=N'ЗадайтеСложныйПароль', CHECK_POLICY=OFF, DEFAULT_DATABASE=[StopNet4];"
sqlcmd -S '.\MSSQLSERVER2019' -E -d StopNet4 -Q "IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name='skud_reader') CREATE USER [skud_reader] FOR LOGIN [skud_reader]; ALTER ROLE [db_datareader] ADD MEMBER [skud_reader]; PRINT 'DONE_OK';"
```

### Вариант В — если пароль `sa` неизвестен, а `-E` не пускает
Официальный режим обслуживания Microsoft (`/mSQLCMD`, 15–20 секунд, пароль `sa` и настройки STOP-Net не изменяются).

> **Важно в PowerShell:** имя службы с символом `$` обязательно берите в **одинарные кавычки** `'MSSQL$MSSQLSERVER2019'` (если инстанс называется иначе — проверьте через `Get-Service *MSSQL*`).

```powershell
net stop 'MSSQL$MSSQLSERVER2019' /y
net start 'MSSQL$MSSQLSERVER2019' /mSQLCMD
sqlcmd -S '.\MSSQLSERVER2019' -E -Q "IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name='skud_reader') CREATE LOGIN [skud_reader] WITH PASSWORD=N'ЗадайтеСложныйПароль', CHECK_POLICY=OFF, DEFAULT_DATABASE=[StopNet4]; ELSE ALTER LOGIN [skud_reader] WITH PASSWORD=N'ЗадайтеСложныйПароль', CHECK_POLICY=OFF;"
sqlcmd -S '.\MSSQLSERVER2019' -E -d StopNet4 -Q "IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name='skud_reader') CREATE USER [skud_reader] FOR LOGIN [skud_reader]; ALTER ROLE [db_datareader] ADD MEMBER [skud_reader]; PRINT 'DONE_OK';"
net stop 'MSSQL$MSSQLSERVER2019' /y
net start 'MSSQL$MSSQLSERVER2019'
```

Результат должен завершиться строкой **`DONE_OK`**.

*(Также при добавлении нескольких серверов удобно завести в SQL Server только чтение и запретить вход локально/запись; `db_datareader` по умолчанию запрещает `INSERT`/`UPDATE`/`DELETE`.)*

---

## Шаг 2. Проверка TCP-порта и Windows Firewall на сервере STOP-Net

1. Узнайте TCP-порт SQL Server в PowerShell:
```powershell
Get-NetTCPConnection -State Listen | Where-Object { (Get-Process -Id $_.OwningProcess -ErrorAction SilentlyContinue).Name -eq 'sqlservr' } | Select-Object LocalAddress, LocalPort
```
2. Разрешите входящее подключение **только от локального IP веб-сервера HestiaCP** (например `192.168.67.2`):
```powershell
New-NetFirewallRule -DisplayName "SKUD ReadOnly SQL" -Direction Inbound -Protocol TCP -LocalPort 1433,49736 -RemoteAddress 192.168.67.2 -Action Allow
```
*(Рекомендация: в **SQL Server Configuration Manager → Протоколы → TCP/IP → IPAll** можно очистить «Динамические TCP-порты» и задать постоянный `TCP-порт = 1433`, затем перезапустить службу SQL Server — тогда порт не поменяется после перезагрузки.)*

---

## Шаг 3. Проверка связи с веб-сервера HestiaCP (`root@adm`)

```bash
timeout 3 bash -c 'cat < /dev/null > /dev/tcp/IP_СЕРВЕРА/ПОРТ' && echo "PORT_OPEN" || echo "PORT_CLOSED"
TDSVER=7.4 php -r "new PDO('dblib:version=7.4;host=IP_СЕРВЕРА:ПОРТ;dbname=StopNet4;charset=UTF-8', 'skud_reader', 'ПАРОЛЬ'); echo 'CONNECTED_OK' . PHP_EOL;"
```

Если в `/etc/freetds/freetds.conf` ещё не указана версия протокола `7.4`, добавьте в секцию `[global]`:
```ini
[global]
    tds version = 7.4
    client charset = UTF-8
```

---

## Шаг 4. Добавление предприятия в панели СКУД и настройка КПП / филиалов

1. Войдите под глобальным суперадминистратором и откройте **«Серверы STOP-Net»** → нажмите **«+ Добавить предприятие»**.
2. Заполните название (например: `Агропроминвест 08`, `Элеватор №2`, `Офис Днепр`), IP, порт (или `0` + имя инстанса `MSSQLSERVER2019`), базу `StopNet4`, логин `skud_reader` и пароль.
3. Нажмите **«🔍 Проверить и осмотреть БД»** → **«Выполнить проверку (только SELECT)»**.
4. Система автоматически найдёт таблицы STOP-Net 4.0 (`tblEmployees` + `tblEvents_*`) и покажет кнопку **«Подставить найденные SQL-запросы»** — нажмите её.
5. В настройках сервера включите **«Синхронизация: Включена»** и нажмите **«🔄 Синхр. (7 дн)»**.
6. Нажмите **«🚪 КПП и филиалы»**:
   - В разделе **«Точки доступа»** оставьте галочку **«Считать КПП»** **только на входных проходных/турникетах** (например `Турникет_КПП_API08`).
   - Снимите галочку с внутренних дверей (`Дверь_Лаборатория_API08`, кабинеты, склады) — они останутся видны при детальном клике по сотруднику с пометкой `Внутр. дверь (не в табеле)`, но **больше не будут портить** время ухода, отработанные часы и счётчик людей на территории.
   - Если на одном сервере несколько филиалов или удалённых площадок со своими проходными — создайте филиалы в этом же окне и выберите для каждого КПП и/или подразделения свой филиал.

После этого в верхней панели сайта выберите нужное **«Предприятие (СКУД)»** и **«Филиал / группа»** — все дашборды, отчёты, проходная и Excel-выгрузки будут фильтроваться автоматически.
