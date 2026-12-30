# Docker 部署 | Docker Deployment

镜像 `ghcr.io/anankke/sspanel-uim` 包含面板代码、PHP 8.4 与 FrankenPHP（内置 Caddy，自动签发与续期 HTTPS 证书），以非 root 用户运行，支持 amd64 与 arm64。FrankenPHP 以经典模式运行，每个请求独立执行一次 PHP 脚本，与 php-fpm 相同，不使用常驻 worker 模式。

The image `ghcr.io/anankke/sspanel-uim` contains the panel, PHP 8.4 and FrankenPHP (Caddy with automatic HTTPS). It runs as a non-root user on amd64 and arm64. FrankenPHP runs in classic mode: every request executes the PHP script afresh, as with php-fpm; worker mode is not used.

## 快速开始 | Quick Start

```bash
mkdir sspanel && cd sspanel
curl -fsSLO https://raw.githubusercontent.com/Anankke/SSPanel-UIM/master/docker/compose.yaml
cat > .env <<EOF
SSPANEL_BASE_URL=https://panel.example.com
SSPANEL_DB_PASSWORD=$(openssl rand -hex 24)
EOF
docker compose up -d
docker compose exec web php xcat Tool createAdmin admin@example.com 'your-password'
```

域名需先解析到本机，80 与 443 端口可从公网访问，证书在首次启动时自动申请。首次启动由 `init` 服务建库、运行迁移并导入默认设置，完成后才启动 `web` 与 `cron`。

Point the domain at this host and open ports 80 and 443 first; the certificate is obtained on first start. On first start the `init` service creates the schema, runs migrations and imports default settings; `web` and `cron` start only after it succeeds.

## 服务 | Services

| 服务 Service | 作用 Role |
|---|---|
| `init` | 每次 `docker compose up` 运行一次：等待数据库、运行 `xcat Migration latest` 与 `xcat Tool importSetting` 后退出；任一失败则以非零退出，`web`、`cron` 与 `push` 不启动 / Runs once per `docker compose up`: waits for the database, runs `xcat Migration latest` and `xcat Tool importSetting`, then exits; if either fails it exits non-zero and `web`, `cron` and `push` are not started |
| `web` | 网站与节点 API，不运行迁移 / Website and node API; never runs migrations |
| `cron` | 每 5 分钟运行 `php xcat Cron`（supercronic） / Runs `php xcat Cron` every 5 minutes (supercronic) |
| `push` | 把用户和节点的改动几秒内推给连着的节点，支持的后端是 Xboard-Node；停了的话节点照旧每分钟来取 / Tells connected nodes of changed users and nodes within seconds, for Xboard-Node; without it nodes ask every minute as before |
| `mariadb` | MariaDB 11.8 |
| `redis` | Redis 8，只保存限流计数与临时验证状态，不持久化 / Holds rate limits and short-lived verification state only, not persisted |

外部监控可以探测 `/healthz`：正常返回 200；数据库连不上、定时任务停止或目录不可写时返回 503。

Monitors can probe `/healthz`: 200 when all is well, 503 when the database is unreachable, the scheduled tasks have stopped or a directory is not writable.

支持的部署形态是单机 `docker compose`；多个 `web` 副本同时首次启动不在支持范围内。

The supported deployment is a single-host `docker compose`; several `web` replicas starting for the first time at once is not supported.

## 配置 | Configuration

`.env` 中的变量 / Variables in `.env`:

| 变量 Variable | 默认 Default | 说明 Description |
|---|---|---|
| `SSPANEL_BASE_URL` | 必填 required | 站点地址，`https://` 开头、不以 `/` 结尾 / Site address, starting with `https://`, no trailing slash |
| `SSPANEL_DB_PASSWORD` | 必填 required | 数据库密码，同时用于创建 MariaDB 用户；用 SQLite 也要留着这一行 / Database password, also used to create the MariaDB user; keep the line with SQLite too |
| `SSPANEL_VERSION` | `latest` | 镜像版本 / Image tag |
| `SSPANEL_IMAGE` | `ghcr.io/anankke/sspanel-uim` | 镜像仓库，可换成镜像站 / Image repository, e.g. a mirror |
| `SSPANEL_HTTP_PORT`、`SSPANEL_HTTPS_PORT` | `80`、`443` | 宿主机端口，可写成 `127.0.0.1:8080` / Host ports, may be `127.0.0.1:8080` |
| `SERVER_NAME` | `SSPANEL_BASE_URL` 的域名 / host of `SSPANEL_BASE_URL` | Caddy 站点地址，几个域名用逗号隔开；`:80` 表示只提供 HTTP / Caddy site address, several separated by commas; `:80` serves plain HTTP only |
| `SSPANEL_KEY`、`SSPANEL_MU_KEY` | 首次启动随机生成 / generated on first start | Cookie 密钥与节点通信密钥 / Cookie key and node API key |
| `SSPANEL_DB_DRIVER` | `mariadb` | 数据库的种类：`mariadb`、`mysql`、`pgsql`（PostgreSQL）或 `sqlite`，见[用别的数据库](#用别的数据库--another-database) / Kind of database, see [Another Database](#用别的数据库--another-database) |
| `SSPANEL_DB_HOST`、`SSPANEL_DB_PORT`、`SSPANEL_DB_DATABASE`、`SSPANEL_DB_USERNAME` | `mariadb`、`3306`（PostgreSQL `5432`）、`sspanel`（SQLite `/data/sspanel/sspanel.sqlite`）、`sspanel` | 外部数据库时修改，SQLite 都不用填 / Change for an external database; SQLite needs none of them |
| `SSPANEL_REDIS_HOST`、`SSPANEL_REDIS_PORT`、`SSPANEL_REDIS_PASSWORD` | `redis`、`6379`、空 empty | 外部 Redis 时修改 / Change for an external Redis |

每个 `SSPANEL_*` 变量都可以改用 `<变量名>_FILE` 指向一个文件（如 Docker secrets 的 `/run/secrets/db_password`），文件内容即变量值。

Every `SSPANEL_*` variable can instead be given as `<NAME>_FILE` pointing at a file whose content is the value, e.g. a Docker secret at `/run/secrets/db_password`.

其余设置在后台「设置」里改，存在数据库中。

Everything else is set in the admin area and kept in the database.

少数设置（密钥、时区、邀请链接、Redis 细节等）和订阅模板在数据卷里：首次启动生成 `/data/sspanel/.config.php` 与 `/data/sspanel/appprofile.php`，之后不再覆盖。没有在这两个文件里改写的，用当前镜像的默认值，随镜像升级更新。在 `appprofile.php` 里放了默认模板的拷贝的，换了版本后第一次启动时，`init` 去掉其中从没改过的块，改过的原样保留，原文件存为 `appprofile.php.bak`。要改 Surge、Surfboard 的模板，把 `/app/resources/subscribe/` 里的 `surge.conf`、`surfboard.conf` 复制到 `/data/sspanel/` 再改。修改方式：

A few settings (keys, time zone, invite links, Redis details) and the subscription templates live in the data volume: the first start creates `/data/sspanel/.config.php` and `/data/sspanel/appprofile.php` and never overwrites them. What is not reassigned there takes the defaults of the running image and follows its upgrades. Where `appprofile.php` holds a copy of the default templates, `init` takes out the blocks that were never changed on the first start of another version, keeps the others as they are and leaves the old file as `appprofile.php.bak`. To change the Surge or Surfboard template, copy `surge.conf` or `surfboard.conf` from `/app/resources/subscribe/` to `/data/sspanel/` and edit it there. To edit:

```bash
docker compose exec web vi /data/sspanel/.config.php   # 例如 $_ENV['timeZone'] = 'Asia/Shanghai';
docker compose restart web cron
```

要让邀请链接用别的域名，在 `.config.php` 里加一行 `$_ENV['inviteUrl'] = 'https://go.example.com/invite/';`，邀请码直接接在后面，自己在那个域名上转到站点的 `/auth/register?code=<邀请码>`。

To give invite links a domain of their own, add `$_ENV['inviteUrl'] = 'https://go.example.com/invite/';` to `.config.php`. The code goes right behind it; redirect that domain to `/auth/register?code=<code>` of the site yourself.

`push` 自己发现 `.config.php` 改了并重启，不用管。

`push` notices a changed `.config.php` and restarts by itself.

## 用别的数据库 | Another Database

在第一次 `docker compose up -d` 之前改 `.env`，不用改 `compose.yaml`。备份、恢复、升级的命令都不变。已经在用的站点改这些变量不会把数据搬过去，得到的是一个空站点。

Change `.env` before the first `docker compose up -d`; `compose.yaml` stays as it is, and so do the commands to back up, restore and upgrade. On a site already in use these variables do not move its data: it comes up empty.

PostgreSQL 15 到 19，先在服务器上建好用户和空的库 / PostgreSQL 15 to 19, with the user and an empty database created on the server first:

```sql
CREATE USER sspanel PASSWORD 'your-password';
CREATE DATABASE sspanel OWNER sspanel ENCODING 'UTF8' TEMPLATE template0;
```

```bash
SSPANEL_DB_DRIVER=pgsql
SSPANEL_DB_HOST=192.0.2.10
SSPANEL_DB_PASSWORD=your-password
```

自己的 MariaDB 只改后两行；自己的 MySQL 8.4 以上，第一行写 `SSPANEL_DB_DRIVER=mysql`。`SSPANEL_DB_HOST` 是从容器里连的地址，数据库装在本机时也不能写 `127.0.0.1` 或 `localhost`。

For a MariaDB of your own change only the last two lines; for MySQL 8.4 or later the first is `SSPANEL_DB_DRIVER=mysql`. `SSPANEL_DB_HOST` is reached from inside a container, so it cannot be `127.0.0.1` or `localhost` even when the database runs on this host.

SQLite，只适合用户不多的站点；数据库文件是数据卷里的 `/data/sspanel/sspanel.sqlite`，首次启动时自动建立 / SQLite, for sites with few users; the database is the file `/data/sspanel/sspanel.sqlite` in the data volume, created on first start:

```bash
SSPANEL_DB_DRIVER=sqlite
```

自带的 `mariadb` 这时仍会启动，空着不用。不想让它运行，就删除 `compose.yaml` 中的 `mariadb` 服务与 `init` 的 `depends_on.mariadb`。

The bundled `mariadb` still starts and stays unused. To do without it, remove the `mariadb` service and `init`'s `depends_on.mariadb` from `compose.yaml`.

### SQL Server

镜像不带 SQL Server 的驱动，因为安装它就是接受微软的许可条款（<https://aka.ms/odbc18eula>）。接受的话，在 `compose.yaml` 旁边建一个 `Dockerfile`，在官方镜像上加一层：

The image does not include the SQL Server driver, because installing it means accepting Microsoft's license terms (<https://aka.ms/odbc18eula>). If you accept them, add a layer to the image with a `Dockerfile` next to `compose.yaml`:

```dockerfile
ARG SSPANEL_VERSION=latest
FROM ghcr.io/anankke/sspanel-uim:${SSPANEL_VERSION}
USER root
RUN install-php-extensions pdo_sqlsrv
USER www-data
```

先在服务器（SQL Server 2019 以上）上建好空的库，数据库用户要是它的 `db_owner`。建议打开快照隔离，在库里运行一次 `ALTER DATABASE [sspanel] SET ALLOW_SNAPSHOT_ISOLATION ON`，不然备份完成之前网站的写入都要等。哪些东西备份不了，见[文档站](https://docs.sspanel.io/docs/installation/manual-install#用别的数据库)。

Create an empty database on the server (SQL Server 2019 or later) first; the database user has to be its `db_owner`. Turn on snapshot isolation by running `ALTER DATABASE [sspanel] SET ALLOW_SNAPSHOT_ISOLATION ON` in it once, or writes of the site wait until a backup is done. What cannot be backed up is listed in the [documentation](https://docs.sspanel.io/docs/installation/manual-install#用别的数据库).

`.env`:

```bash
SSPANEL_IMAGE=sspanel-uim-sqlsrv
SSPANEL_DB_DRIVER=sqlsrv
SSPANEL_DB_HOST=192.0.2.10
SSPANEL_DB_USERNAME=sspanel
SSPANEL_DB_PASSWORD=your-password
```

```bash
docker build --pull -t sspanel-uim-sqlsrv .
docker compose up -d
```

`.env` 里固定了 `SSPANEL_VERSION` 的，构建时带上同一个版本号：`docker build --pull --build-arg SSPANEL_VERSION=<版本> -t sspanel-uim-sqlsrv:<版本> .`

With `SSPANEL_VERSION` pinned in `.env`, build that version: `docker build --pull --build-arg SSPANEL_VERSION=<version> -t sspanel-uim-sqlsrv:<version> .`

升级时不运行 `docker compose pull`，重新构建后再运行 `docker compose up -d`；退回旧版本也要先构建那个版本。备份和恢复都和别的库一样。

To upgrade, build again instead of running `docker compose pull`, then run `docker compose up -d`; to go back to an older version, build that version first. Backing up and restoring work as with the other databases.

## 反向代理与 CDN | Behind a Reverse Proxy or CDN

前面已有一层负责证书（Nginx、Cloudflare 等）时，让容器只提供 HTTP，并只信任该代理传来的 `X-Forwarded-For`。默认不信任任何转发头，面板记录的地址是直接连接方的地址。

When another layer (Nginx, Cloudflare, …) terminates TLS, serve plain HTTP and trust `X-Forwarded-For` only from that proxy. By default no forwarded header is trusted and the panel records the address of the direct peer.

`.env`:

```bash
SERVER_NAME=:80
SSPANEL_HTTP_PORT=127.0.0.1:8080   # 代理在本机时 / when the proxy runs on this host
```

`compose.yaml` 中 `web` 增加 / add to `web` in `compose.yaml`:

```yaml
    environment:
      CADDY_GLOBAL_OPTIONS: |
        servers {
          trusted_proxies static 127.0.0.1/32 172.16.0.0/12
          trusted_proxies_strict
          client_ip_headers X-Forwarded-For
        }
```

`trusted_proxies` 填前置代理的地址段：本机 Nginx 写 Docker 网桥网段（如上，同时会信任本机所有 Docker 网桥上的容器），Cloudflare 写其公布的 IP 段（<https://www.cloudflare.com/ips/>），Cloudflare 的 `client_ip_headers` 用 `CF-Connecting-IP`。`trusted_proxies_strict` 让 Caddy 从 `X-Forwarded-For` 的最右端取第一个不受信任的地址，客户端自己伪造的值不会被采用。

List the proxy's addresses in `trusted_proxies`: the Docker bridge range for an Nginx on the same host (as above, which also trusts every container on the host's Docker bridges), or Cloudflare's published ranges (<https://www.cloudflare.com/ips/>) with `client_ip_headers CF-Connecting-IP`. `trusted_proxies_strict` makes Caddy take the right-most untrusted address in `X-Forwarded-For`, so a value forged by the client is ignored.

## 升级 | Upgrade

在放 `compose.yaml` 的目录里运行，`<新版本号>` 换成要升到的版本，例如 `26.6.0`：

In the directory of `compose.yaml`, with the version to upgrade to, such as `26.6.0`, in place of `<新版本号>`:

```bash
sed -i '/^[^#]*SSPANEL_VERSION *=[^#a-z]*[0-9<]/s/=.*/=<新版本号>/' .env && docker compose pull && docker compose up -d
```

`.env` 里固定了 `SSPANEL_VERSION` 的，这一行会改成新版本；没有固定的，升到最新版。`init` 用新镜像自动运行迁移；迁移失败时 `docker compose up -d` 报错，`web` 与 `cron` 不启动，原因见 `docker compose logs init`。改好以后再运行一次 `docker compose up -d`，或者照下面[退回旧版本](#退回旧版本--going-back)。

A version pinned as `SSPANEL_VERSION` in `.env` becomes the new one; without one the site goes to the latest. `init` runs the migrations of the new image; if one fails `docker compose up -d` reports it, `web` and `cron` are not started, and `docker compose logs init` shows why. Fix that and run `docker compose up -d` again, or [go back](#退回旧版本--going-back) to the old version as below.

上一次升级中途断电、数据库停掉或者被强行结束的，也是再运行一次 `docker compose up -d`，它接着做。

The same goes for a try that was cut off by a power failure, a stopped database or a kill: run `docker compose up -d` again and it goes on.

### 加上 `push` 服务 | Adding the `push` Service

`compose.yaml` 是 26.4.1 及以前下载的，里面没有 `push`，节点照旧每分钟来取一次，不换也行。想要几秒内生效，在放 `compose.yaml` 的目录里重新下载它；自己改过这个文件的，先记下改动，换完再改回去：

A `compose.yaml` from 26.4.1 or earlier has no `push`: nodes ask every minute as before, and it can stay that way. For changes within seconds, download it again in its directory; if you have edited the file, note your changes first and make them again:

```bash
cp compose.yaml compose.yaml.bak && curl -fsSLO https://raw.githubusercontent.com/Anankke/SSPanel-UIM/master/docker/compose.yaml && docker compose up -d
```

## 备份与恢复 | Backup and Restore

换成另一个版本的镜像后第一次 `docker compose up -d`，`init` 会先备份再运行迁移；备份失败则停下，数据库不动。也可以随时手动备份：

The first `docker compose up -d` with an image of another version makes `init` back up the site before it runs migrations; if the backup fails it stops and leaves the database alone. To back up at any time:

```bash
docker compose exec web php xcat Backup
docker compose cp web:/data/sspanel/backups .   # 拷出来，存到别的机器 / copy them out and keep them elsewhere
```

每份备份是一个 zip，包含整个数据库、`.config.php` 与站点自己的订阅模板，存放在 `/data/sspanel/backups`。升级时自动存的（文件名以 `upgrade-` 或 `failed-` 开头）满 30 天、又不是最近两次成功升级之前的，下一次升级成功后删掉；自己存的不会删。要留住哪一份，给它改个名。

Each backup is a zip with the whole database, `.config.php` and the subscription templates of the site, kept in `/data/sspanel/backups`. Those that upgrades make (names that begin with `upgrade-` or `failed-`) are deleted after the next successful upgrade once they are 30 days old, except the ones from before the last two successful upgrades; those you make are never deleted. To keep one, rename it.

恢复 / To restore:

```bash
docker compose run --rm init php xcat Restore   # 列出备份，文件名里是站点时区的备份时间 / list them, named after the time of the backup in the time zone of the site
docker compose run --rm init php xcat Restore storage/backups/<文件 file>.zip   # 问到时输入 y / answer y
```

网站和定时任务会自己停下，恢复完再开，不用先停容器。备份比现在的版本旧时，再问一次要不要接着升到现在的版本。中途断了，再运行一次同一条命令。

The site and the scheduled tasks stop by themselves and go on when it is done, so there is no need to stop the containers. For a backup from an older version it asks whether to go on to the present one. If it is cut off, run the same command again.

### 退回旧版本 | Going Back

迁移运行后不能只换回旧版本的镜像，数据库要一起退。在放 `compose.yaml` 的目录里运行，问到时输入 `y`：

After its migrations have run, a new version cannot simply be replaced by the older image; the database has to go back with it. In the directory of `compose.yaml`, and answer `y`:

```bash
docker compose run --rm -u root -v "$PWD/.env:/.env" init php docker/rollback.php && docker compose up -d
```

数据库、`.config.php` 和订阅模板回到上一次升级之前，`.env` 里的 `SSPANEL_VERSION` 改成升级前的版本，升级之后的订单、用户和设置都会丢失。升级失败、网站没起来时也用这一条，不要先改 `.env`。中途断了，再运行一次。

The database, `.config.php` and the subscription templates go back to before the last upgrade, and `SSPANEL_VERSION` in `.env` becomes the version from before it; orders, users and settings since the upgrade are lost. Use the same command when an upgrade has failed and the site is down, without changing `.env` first. If it is cut off, run it again.

以后要再升级，还是用[升级](#升级--upgrade)那一条命令。同一次升级没做完的，再运行 `docker compose up -d` 不会再存一份备份。

To upgrade again later, use the command of [Upgrade](#升级--upgrade) as usual. Running `docker compose up -d` again after a failed upgrade does not make another backup.

## 数据 | Data

| 位置 Location | 内容 Content |
|---|---|
| 卷 volume `data` → `/data` | `sspanel/.config.php`、`sspanel/appprofile.php`、`sspanel/surge.conf`、`sspanel/surfboard.conf`、`sspanel/backups/`（备份 backups）、`sspanel/geoip/`（GeoIP 数据库 databases）、`sspanel/sspanel.sqlite`（用 SQLite 时的数据库 the database with SQLite）、`caddy/`（证书 certificates） |
| 卷 volume `db` → `/var/lib/mysql` | 自带的 MariaDB 的数据库 Database of the bundled MariaDB |

GeoIP 数据库随镜像发布一份；在后台填了 MaxMind 账号 ID 和许可证密钥以后，`cron` 自动下载新的，存在 `/data/sspanel/geoip`，优先使用。客户端下载请使用 R2 模式，打开以后 `cron` 自动把文件传上去。

The image comes with GeoIP databases; once the MaxMind account ID and license key are set in the admin area, `cron` downloads newer ones to `/data/sspanel/geoip`, which are used instead. Use R2 mode for client downloads; `cron` uploads the files once it is on.
