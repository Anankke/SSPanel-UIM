{if $link_url !== ''}
    <table role="presentation" align="center" border="0" cellpadding="0" cellspacing="0" style="margin:28px auto 16px;">
        <tr>
            <td align="center" bgcolor="#206BC4" style="background-color:#206BC4;border-radius:6px;">
                <a href="{$link_url|escape}" style="display:inline-block;padding:12px 32px;color:#FFFFFF;font-family:'Open Sans', Tahoma, Verdana, sans-serif;font-size:16px;font-weight:600;line-height:24px;text-decoration:none;" target="_blank">{$link_label|escape}</a>
            </td>
        </tr>
    </table>
    <a href="{$link_url|escape}" style="color:#505050;font-family:'Open Sans', Tahoma, Verdana, sans-serif;font-size:13px;line-height:20px;text-decoration:none;word-break:break-all;" target="_blank">{$link_url|escape}</a>
{/if}
