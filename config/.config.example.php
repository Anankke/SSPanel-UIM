<?php

// 这里只放连接数据库之前就要用的设置、密钥和地址，其余的在后台「设置」里

//基本设置---------------------------------------------------------------------------------------------------------------
$_ENV['key'] = 'ChangeMe';     // Cookie加密密钥，留着 ChangeMe，php xcat Migration new 会换成随机字符串
$_ENV['pwdMethod'] = 'bcrypt'; // 密码加密 可选 bcrypt, argon2i, argon2id
$_ENV['salt'] = '';            // bcrypt/argon2i/argon2id 会忽略此项

$_ENV['debug'] = false;                   // debug模式开关，生产环境请保持为false
$_ENV['timeZone'] = 'Asia/Shanghai';      // 需使用 PHP 兼容的时区格式
$_ENV['baseUrl'] = 'https://example.com'; // 站点地址，必须以https://开头，不要以/结尾
$_ENV['subUrl'] = $_ENV['baseUrl'];       // 订阅地址，如需和站点地址相同，请不要修改
$_ENV['callbackUrl'] = $_ENV['baseUrl'];  // 第三方打进来用的地址：支付网关通知付款结果、Telegram 机器人；它们访问不到站点地址时才需要改
$_ENV['mailUrl'] = $_ENV['baseUrl'];      // 发给用户的邮件和通知里的链接用的地址，用户打不开站点地址时才需要改
$_ENV['inviteUrl'] = '';                  // 邀请链接前半截，例如 https://go.example.com/invite/，要自己转到 /auth/register?code=邀请码；留空用 mailUrl 的注册页

// WebAPI
$_ENV['webAPIUrl'] = $_ENV['baseUrl']; // WebAPI地址，如需和站点地址相同，请不要修改
$_ENV['muKey'] = 'ChangeMe';           // WebAPI密钥，用于节点服务端与面板通信，留着 ChangeMe，php xcat Migration new 会换成随机字符串

//数据库设置--------------------------------------------------------------------------------------------------------------
// db_host|db_socket 二选一，若设置 db_socket 则 db_host 会被忽略，不用请留空
// db_host 例: localhost（可解析的主机名）, 127.0.0.1（IP 地址）
// db_socket 例：/var/run/mysqld/mysqld.sock（需使用绝对地址）
// db_driver 可选 mariadb、mysql、pgsql（PostgreSQL）、sqlite、sqlsrv（SQL Server）
// 用 sqlite 时只填 db_database，写数据库文件的绝对路径，文件由 php xcat Migration new 建；它所在的目录要先建好，网站用户和跑定时任务的用户都要能写
$_ENV['db_driver'] = 'mariadb';
$_ENV['db_host'] = '';
$_ENV['db_socket'] = '';
$_ENV['db_database'] = 'sspanel'; // 数据库名
$_ENV['db_username'] = 'root';    // 数据库用户名
$_ENV['db_password'] = 'sspanel'; // 用户密码
$_ENV['db_port'] = '3306';        // 端口
#读写分离相关配置
$_ENV['enable_db_rw_split'] = false; // 是否开启读写分离
$_ENV['read_db_hosts'] = [''];       // 从库地址，可配置多个
$_ENV['write_db_host'] = '';         // 主库地址
#高级
$_ENV['db_charset'] = 'utf8mb4';
$_ENV['db_collation'] = 'utf8mb4_unicode_ci';
$_ENV['db_prefix'] = '';

//Redis设置--------------------------------------------------------------------------------------------------------------
$_ENV['redis_host'] = '127.0.0.1';    // Redis地址，使用unix domain socket时填写文件路径
$_ENV['redis_port'] = 6379;           // Redis端口，使用unix domain socket时填写-1
$_ENV['redis_db'] = 0;                // Redis数据库编号，留空则使用默认的0
$_ENV['redis_connect_timeout'] = 2.0; // Redis连接超时时间，单位秒
$_ENV['redis_read_timeout'] = 8.0;    // Redis读取超时时间，单位秒
$_ENV['redis_username'] = '';         // Redis用户名，留空则不使用用户名连接
$_ENV['redis_password'] = '';         // Redis密码，留空则无密码
$_ENV['redis_ssl'] = false;           // 是否使用SSL连接Redis，如果使用了SSL，那么Redis端口应为Redis实例的TLS端口
$_ENV['redis_ssl_context'] = [];      // 使用SSL时的上下文选项，参考 https://www.php.net/manual/zh/context.ssl.php

//Other-----------------------------------------------------------------------------------------------------------------
// https://sentry.io for production debugging
$_ENV['sentry_dsn'] = '';
