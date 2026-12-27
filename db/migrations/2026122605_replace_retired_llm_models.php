<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;

return new class() extends Migration {
    /**
     * Only what is still at the old default: a model that the site chose stays.
     */
    public function up(): void
    {
        $settings = DB::connection()->table('config');
        $vertex = (clone $settings)->where('item', 'vertex_ai_model_id')->value('value');

        if ($vertex === 'gemini-1.5-flash-preview-0514') {
            (clone $settings)->where('item', 'vertex_ai_location')->where('value', 'us-central1')->update(['value' => 'global']);
        }

        foreach ([
            ['openai_model_id', 'gpt-4o', 'gpt-6-luna'],
            ['google_ai_model_id', 'gemini-1.5-flash', 'gemini-3.5-flash-lite'],
            ['vertex_ai_model_id', 'gemini-1.5-flash-preview-0514', 'gemini-3.5-flash-lite'],
            ['cf_workers_ai_model_id', '@cf/meta/llama-3-8b-instruct', '@cf/zai-org/glm-4.7-flash'],
            ['anthropic_model_id', 'claude-3-sonnet-20240229', 'claude-haiku-5-5'],
            ['aws_bedrock_model_id', 'meta.llama3-8b-instruct-v1:0', 'global.amazon.nova-2-lite-v1:0'],
        ] as [$item, $retired, $model]) {
            (clone $settings)->where('item', $item)->where('value', $retired)->update(['value' => $model]);
        }
    }
};
