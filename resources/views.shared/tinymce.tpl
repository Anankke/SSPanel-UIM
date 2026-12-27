<script src="//cdnjs.cloudflare.com/ajax/libs/tinymce/7.2.0/tinymce.min.js"></script>

<script>
    document.addEventListener("DOMContentLoaded", function () {
        const dark = {if $user->is_dark_mode === 2}window.matchMedia('(prefers-color-scheme: dark)').matches{elseif $user->is_dark_mode === 1}true{else}false{/if};

        tinyMCE.baseURL = '//cdnjs.cloudflare.com/ajax/libs/tinymce/7.2.0';
        tinyMCE.suffix = '.min';
        tinyMCE.init({
            selector: '#tinymce',
            menubar: false,
            statusbar: false,
            plugins:
                'advlist autolink lists link image charmap preview anchor searchreplace visualblocks ' +
                'code insertdatetime media table',
            toolbar: 'undo redo | bold italic backcolor link | styles | fontsize | lineheight | alignleft aligncenter ' +
                'alignright alignjustify | bullist numlist outdent indent | removeformat | code',
            content_style: 'body { font-size: 14px; }',
            skin: dark ? 'oxide-dark' : 'oxide',
            content_css: dark ? 'dark' : 'default',
        });
    })
</script>
