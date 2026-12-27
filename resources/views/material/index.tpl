<!DOCTYPE HTML>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="robots" content="noindex">
    <title>{$config['appName']}</title>
    <script>
        const invite = window.location.hash.match(/^#\/register\?(?:.*&)?code=([^&]+)/);
        window.location.href = invite ? "/auth/register?code=" + invite[1] : "{if $user->isLogin}/user{else}/auth/login{/if}"
    </script>
</head>
</html>
