{include file='dialog.tpl'}

<script src="/theme/material/js/theme.js"></script>
<script src="/assets/js/panel.js"></script>
<script>console.table([['数据库查询', '执行时间'], ['{count($queryLog)} 次', '{$optTime} ms']])</script>

{include file='telemetry.tpl'}
