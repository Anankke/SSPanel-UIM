                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-block btn-brand" type="button" id="save-setting">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script>
    document.getElementById('save-setting').addEventListener('click', function () {
        request('POST', '{$url}', {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}')?.value,
            {/foreach}
            {foreach $payment_gateways|default:[] as $gateway}
            {$gateway}: document.getElementById('{$gateway}_enable').checked,
            {/foreach}
        }, (result) => Object.entries(result.data ?? {}).forEach(([id, value]) => setValue(id, value)));
    });
</script>
