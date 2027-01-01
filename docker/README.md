# Docker 部署 | Docker Deployment

备份、恢复、换数据库、反向代理与 CDN 见[文档站](https://docs.sspanel.io/docs/installation/docker-install)。

Backing up, restoring, other databases, reverse proxies and CDNs: see the [documentation](https://docs.sspanel.io/docs/installation/docker-install) (in Chinese).

## 快速开始 | Quick Start

域名先解析到本机，80 与 443 端口可从公网访问。

Point the domain at this host and open ports 80 and 443 first.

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

## 配置 | Configuration

`.env` 中的变量 / Variables in `.env`:

| 变量 Variable | 默认 Default | 说明 Description |
|---|---|---|
| `SSPANEL_BASE_URL` | 必填 required | `https://` 开头、不以 `/` 结尾 / Starts with `https://`, no trailing slash |
| `SSPANEL_DB_PASSWORD` | 必填 required | 用 SQLite 也要留着这一行 / Keep the line with SQLite too |
| `SSPANEL_VERSION` | `latest` | 镜像版本 / Image tag |
| `SSPANEL_IMAGE` | `ghcr.io/anankke/sspanel-uim` | 可换成镜像站 / May be a mirror |
| `SSPANEL_HTTP_PORT`、`SSPANEL_HTTPS_PORT` | `80`、`443` | 可写成 `127.0.0.1:8080` / May be `127.0.0.1:8080` |
| `SERVER_NAME` | `SSPANEL_BASE_URL` 的域名 / host of `SSPANEL_BASE_URL` | 几个域名用逗号隔开；`:80` 表示只提供 HTTP / Several separated by commas; `:80` serves plain HTTP only |
| `SSPANEL_KEY`、`SSPANEL_MU_KEY` | 首次启动随机生成 / generated on first start | Cookie 密钥与节点通信密钥 / Cookie key and node API key |
| `SSPANEL_DB_DRIVER` | `mariadb` | `mariadb`、`mysql`、`pgsql`、`sqlite` 或 [`sqlsrv`](https://docs.sspanel.io/docs/installation/docker-install#sql-server)，见[用别的数据库](https://docs.sspanel.io/docs/installation/docker-install#用别的数据库) / See [other databases](https://docs.sspanel.io/docs/installation/docker-install#用别的数据库) |
| `SSPANEL_DB_HOST`、`SSPANEL_DB_PORT`、`SSPANEL_DB_DATABASE`、`SSPANEL_DB_USERNAME` | `mariadb`、`3306`（PostgreSQL `5432`，SQL Server `1433`）、`sspanel`（SQLite 可填绝对路径或相对于项目根目录的相对路径，Docker 默认 `/data/sspanel/sspanel.sqlite`）、`sspanel` | 外部数据库时修改 / Change for an external database |
| `SSPANEL_REDIS_HOST`、`SSPANEL_REDIS_PORT`、`SSPANEL_REDIS_PASSWORD` | `redis`、`6379`、空 empty | 外部 Redis 时修改 / Change for an external Redis |

`SSPANEL_KEY` 这类也可以写成 `SSPANEL_KEY_FILE`，指向容器里的一个文件。

Keys can also be read from a file in the container, such as `SSPANEL_KEY_FILE` for `SSPANEL_KEY`.

时区等少数设置写在 `/data/sspanel/.config.php` 末尾，例如 `$_ENV['timeZone'] = 'Asia/Shanghai';` / A few settings, such as the time zone above, go at the end of `/data/sspanel/.config.php`:

```bash
docker compose exec web vi /data/sspanel/.config.php
docker compose restart web cron
```

客户端下载请使用 R2 模式。

Use R2 mode for client downloads.

## 升级 | Upgrade

在放 `compose.yaml` 的目录里运行，`<新版本号>` 换成要升到的版本。`.env` 里没写 `SSPANEL_VERSION` 或写着 `latest` 的升到最新版。报错时用 `docker compose logs init` 看原因，修好后再运行一次 `docker compose up -d`，见[文档站](https://docs.sspanel.io/docs/installation/docker-install#升级)。

In the directory of `compose.yaml`, with the version to upgrade to in place of `<新版本号>`. Without `SSPANEL_VERSION` in `.env`, or with `latest`, the site goes to the latest. If it fails, `docker compose logs init` shows why; fix that and run `docker compose up -d` again, see the [documentation](https://docs.sspanel.io/docs/installation/docker-install#升级).

```bash
sed -i '/^[^#]*SSPANEL_VERSION *=[^#a-z]*[0-9<]/s/=.*/=<新版本号>/' .env && docker compose pull && docker compose up -d
```

### 退回旧版本 | Going Back

升级之后的订单、用户、设置，和对 `.config.php`、订阅模板的修改都会丢失。问到时输入 `y`，不要先改 `.env`：

Orders, users, settings and changes to `.config.php` and the subscription templates since the upgrade are lost. Answer `y`, and do not change `.env` first:

```bash
docker compose run --rm -u root -v "$PWD/.env:/.env" init php docker/rollback.php && docker compose up -d
```
