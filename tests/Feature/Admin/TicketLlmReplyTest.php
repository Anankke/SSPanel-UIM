<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;
use App\Services\Tickets;
use GuzzleHttp\Exception\TransferException;
use Tests\Fixtures\OpenAiDouble;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
    $this->ticket = fn (array $comments = [['user', 'u', 'first']]): Ticket => (new Ticket())->create([
        'title' => 'title',
        'content' => json_encode(array_map(static fn (int $id, array $comment): array => array_filter([
            'comment_id' => $id,
            'commenter_type' => $comment[0],
            'commenter_name' => $comment[1],
            'comment' => $comment[2],
            'datetime' => 0,
        ], static fn (mixed $value): bool => $value !== null), array_keys($comments), $comments)),
        'userid' => paymentUser('0')->id,
        'status' => 'open_wait_admin',
    ]);
    $this->answer = fn (Ticket $ticket): ?array => json_decode(
        (string) $this->post("/admin/ticket/{$ticket->id}/llm_reply")->getBody(),
        true
    );
    OpenAiDouble::install();
});

afterEach(function () {
    OpenAiDouble::remove();
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('leaves the ticket alone and tells the admin why when there is no answer', function (array $settings, string $why) {
    foreach ($settings as $item => $value) {
        Config::set($item, $value);
    }

    $ticket = ($this->ticket)();
    $before = $ticket->fresh()->getAttributes();
    OpenAiDouble::$meanwhile = static fn () => throw new TransferException('down');
    $proxy = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://127.0.0.1:9');

    try {
        $answer = ($this->answer)($ticket);
    } finally {
        putenv($proxy === false ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $proxy);
    }

    expect($answer['ret'] ?? null)->toBe(0)
        ->and($answer['msg'])->toContain($why)
        ->and($ticket->fresh()->getAttributes())->toBe($before);
})->with([
    'no backend' => [[], '没有配置'],
    'no key' => [['llm_backend' => 'openai'], 'API Key'],
    'OpenAI out of reach' => [['llm_backend' => 'openai', 'openai_api_key' => 'key'], '请求 LLM 后端失败'],
    'Anthropic out of reach' => [['llm_backend' => 'anthropic', 'anthropic_api_key' => 'key'], '请求 LLM 后端失败'],
    'Google AI out of reach' => [['llm_backend' => 'google-ai', 'google_ai_api_key' => 'key'], '请求 LLM 后端失败'],
    'Vertex AI out of reach' => [['llm_backend' => 'vertex-ai', 'vertex_ai_access_token' => 'key'], '请求 LLM 后端失败'],
    'Cloudflare' => [['llm_backend' => 'cf-workers-ai'], '不支持多轮对话'],
    'Hugging Face' => [['llm_backend' => 'huggingface'], '不支持多轮对话'],
    'AWS Bedrock' => [['llm_backend' => 'aws-bedrock'], '不支持多轮对话'],
]);

it('gives the LLM what each side wrote', function () {
    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');
    $ticket = ($this->ticket)([
        ['user', 'u', 'first'],
        ['admin', 'Admin', 'second'],
        ['llm', 'AI Assistant', 'third'],
        [null, 'Admin', 'fourth'],
        [null, 'u', 'fifth'],
    ]);

    ($this->answer)($ticket);

    expect(array_map(array_values(...), array_slice(OpenAiDouble::$sent[0]['messages'], 1)))->toBe([
        ['user', 'title'],
        ['user', 'first'],
        ['assistant', 'second'],
        ['assistant', 'third'],
        ['assistant', 'fourth'],
        ['user', 'fifth'],
    ])->and(array_column(json_decode($ticket->fresh()->content, true), 'comment'))->toContain('answer');
});

it('keeps what happens to the ticket while the LLM answers', function () {
    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');
    [$answered, $deleted] = [($this->ticket)(), ($this->ticket)()];
    $level = DB::connection()->transactionLevel();

    OpenAiDouble::$meanwhile = static function () use ($answered, $level): void {
        expect(DB::connection()->transactionLevel())->toBe($level);
        Tickets::replyAsUser($answered->id, User::find($answered->userid), 'meanwhile');
    };
    ($this->answer)($answered);
    OpenAiDouble::$meanwhile = static fn () => Tickets::delete($deleted->id);

    expect(array_column(json_decode($answered->fresh()->content, true), 'comment'))->toBe(['first', 'meanwhile', 'answer'])
        ->and(($this->answer)($deleted))->toBe(['ret' => 0, 'msg' => '工单不存在'])
        ->and($deleted->fresh())->toBeNull();
});

it('writes a document or says why it cannot', function () {
    $generate = fn (): array => json_decode(
        (string) $this->post('/admin/docs/generate', ['question' => 'how'])->getBody(),
        true
    );

    expect($generate())->toBe(['ret' => 0, 'msg' => '没有配置 LLM 后端']);

    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');

    expect($generate())->toBe(['ret' => 1, 'msg' => '文档生成成功', 'content' => 'answer']);
});
