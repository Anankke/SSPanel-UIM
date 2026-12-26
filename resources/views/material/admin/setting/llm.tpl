{include file='admin/setting/header.tpl' title='LLM 设置' tabs=[
    'backend' => '设置',
    'openai' => 'OpenAI',
    'google-ai' => 'Google AI',
    'vertex-ai' => 'Vertex AI',
    'huggingface' => 'Hugging Face',
    'cf-workers-ai' => 'Cloudflare Workers AI',
    'anthropic' => 'Anthropic',
    'aws-bedrock' => 'AWS Bedrock'
]}

<div class="tab-pane fade active in" id="backend">
    {include file='admin/setting/select.tpl' id='llm_backend' label='Backend' options=[
        '' => 'None',
        'openai' => 'OpenAI',
        'google-ai' => 'Google AI',
        'vertex-ai' => 'Vertex AI',
        'huggingface' => 'Hugging Face',
        'cf-workers-ai' => 'Cloudflare Workers AI',
        'anthropic' => 'Anthropic',
        'aws-bedrock' => 'AWS Bedrock'
    ]}
</div>

<div class="tab-pane fade" id="openai">
    {include file='admin/setting/input.tpl' id='openai_api_key' label='API Key'}
    {include file='admin/setting/input.tpl' id='openai_model_id' label='Model ID'}
</div>

<div class="tab-pane fade" id="google-ai">
    {include file='admin/setting/input.tpl' id='google_ai_api_key' label='API Key'}
    {include file='admin/setting/input.tpl' id='google_ai_model_id' label='Model ID'}
</div>

<div class="tab-pane fade" id="vertex-ai">
    {include file='admin/setting/input.tpl' id='vertex_ai_access_token' label='Access Token'}
    {include file='admin/setting/input.tpl' id='vertex_ai_location' label='Location'}
    {include file='admin/setting/input.tpl' id='vertex_ai_project_id' label='Project ID'}
    {include file='admin/setting/input.tpl' id='vertex_ai_model_id' label='Model ID'}
</div>

<div class="tab-pane fade" id="huggingface">
    {include file='admin/setting/input.tpl' id='huggingface_api_key' label='API Key'}
    {include file='admin/setting/input.tpl' id='huggingface_endpoint_url' label='Endpoint URL'}
</div>

<div class="tab-pane fade" id="cf-workers-ai">
    {include file='admin/setting/input.tpl' id='cf_workers_ai_account_id' label='Account ID'}
    {include file='admin/setting/input.tpl' id='cf_workers_ai_api_token' label='API Token'}
    {include file='admin/setting/input.tpl' id='cf_workers_ai_model_id' label='Model ID'}
</div>

<div class="tab-pane fade" id="anthropic">
    {include file='admin/setting/input.tpl' id='anthropic_api_key' label='API Key'}
    {include file='admin/setting/input.tpl' id='anthropic_model_id' label='Model ID'}
</div>

<div class="tab-pane fade" id="aws-bedrock">
    {include file='admin/setting/input.tpl' id='aws_bedrock_access_key_id' label='Access Key ID'}
    {include file='admin/setting/input.tpl' id='aws_bedrock_access_key_secret' label='Access Key Secret'}
    {include file='admin/setting/input.tpl' id='aws_bedrock_region' label='Region'}
    {include file='admin/setting/input.tpl' id='aws_bedrock_model_id' label='Model ID'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/llm'}
