<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use ParseError;
use PhpToken;
use RuntimeException;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;
use Throwable;
use function array_column;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function copy;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function in_array;
use function is_file;
use function json_encode;
use function preg_match;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function shell_exec;
use function sprintf;
use function str_contains;
use function str_replace;
use function strtolower;
use function tempnam;
use function trim;
use function unlink;
use function var_export;
use const BASE_PATH;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use const TOKEN_PARSE;

/**
 * @phpstan-type Statement array{text: string, code: string, variable: string|null}
 */
final class AppProfile
{
    /**
     * Of each a site has either the default or its own. Clash rules name the groups, so those two go together.
     */
    private const PARTS = [
        'V2RayJson' => ['V2RayJson_Config'],
        'sing-box' => ['SingBox_Config'],
        'Clash' => ['Clash_Config'],
        'Clash 分组与规则' => ['Clash_Group_Indexes', 'Clash_Group_Config'],
    ];
    private const DEFAULTS = 'config/appprofile.example.php';
    private const OWN = '/config/appprofile.php';
    /** The Docker image has no git: its build puts all versions of the defaults here. */
    private const HISTORY = '/config/appprofile.history';
    private const BLOCKS = [
        T_IF, T_ELSE, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_DO, T_SWITCH, T_TRY, T_CATCH, T_FINALLY, T_DECLARE,
        T_FUNCTION, T_ABSTRACT, T_FINAL, T_READONLY, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM,
    ];
    private const BODIES = [T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const RUNTIME = [
        T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE,
        T_NEW, T_FN, T_FUNCTION, T_EVAL, T_EXIT, T_STRING_VARNAME,
    ];
    private const NEXT_BLOCKS = [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY];
    private const UNSURE = [
        T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE,
        T_NAMESPACE, T_HALT_COMPILER, T_OPEN_TAG_WITH_ECHO, T_GOTO,
    ];
    private const STRICT = 'declare(strict_types=1);';
    private const RUN = <<<'PHP'
[, $app, $file, $result] = $argv;
require $app . '/app/predefine.php';
require $app . '/vendor/autoload.php';
$_ENV = unserialize(stream_get_contents(STDIN));
App\Services\Boot::setTime();
App\Services\DB::init();
set_error_handler(static fn (): bool => true);
(static function () use ($file, $result): void {
    $returned = (static fn (): mixed => require $file)();
    file_put_contents($result, serialize([$returned, $_ENV]));
})();
PHP;
    private const HEADER = <<<'PHP'
<?php

declare(strict_types=1);

// 订阅模板。默认模板在 appprofile.example.php，随升级更新；这里只写要改的部分，例如：
// $_ENV['Clash_Config']['port'] = 7890;
// array_unshift($_ENV['Clash_Group_Config']['rules'], 'DOMAIN-SUFFIX,example.com,🎯 Direct');

require %s;

PHP;

    public function __construct(private readonly string $root = BASE_PATH)
    {
    }

    /**
     * One of the templates as this site uses it, loaded on the first call.
     */
    public static function get(string $variable): mixed
    {
        if (! isset($_ENV[$variable])) {
            (new self())->load();
        }

        return $_ENV[$variable];
    }

    /**
     * Whether this site has a template that has no default.
     */
    public static function has(string $variable): bool
    {
        self::get('Clash_Config');

        return isset($_ENV[$variable]);
    }

    /**
     * A copy of the defaults, or of some parts of them, is not reached by any upgrade. This takes out of the site's own file
     * what it never changed: the parts that are the same as in any version there was.
     *
     * @return array{followed: list<string>, kept: list<string>}|null null if nothing was taken out
     *
     * @throws RuntimeException
     */
    public function shrink(): ?array
    {
        $path = $this->path();
        $source = $this->own();

        if ($source === '') {
            return null;
        }

        try {
            PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (ParseError $e) {
            throw new RuntimeException("config/appprofile.php 第 {$e->getLine()} 行有语法错误，没有改动它：{$e->getMessage()}");
        }

        $statements = $this->statements($source);
        $on_defaults = str_contains(implode(array_column($statements, 'code')), 'appprofile.example.php');
        $assigned = array_column($statements, 'variable');
        $parts = $on_defaults
            ? array_filter(self::PARTS, static fn (array $variables): bool => array_intersect($variables, $assigned) !== [])
            : self::PARTS;

        if ($parts === []) {
            return null;
        }

        [$site, $loaded] = $this->run($this->code($statements));

        if ($site === null || $loaded === null) {
            throw new RuntimeException('config/appprofile.php 运行出错，没有改动它');
        }

        $kept = $parts;
        $shipped = $shipped_code = [];

        foreach ($this->shippedVersions() as $version) {
            $version = $this->statements($version);
            $values = $this->evaluate($version) ?? [];
            $shipped = [...$shipped, ...array_map(static fn (array $statement): string => trim($statement['text']), $version)];
            $shipped_code = [...$shipped_code, ...array_column($version, 'code')];

            foreach ($kept as $name => $variables) {
                $own = array_intersect_key($site, array_flip($variables));
                $is_set_elsewhere = ! $on_defaults && array_diff_key(array_intersect_key($loaded, array_flip($variables)), $own) !== [];

                if (! $is_set_elsewhere && $own === array_intersect_key($values, $own)) {
                    unset($kept[$name]);
                }
            }
        }

        $kept = array_filter(
            $parts,
            fn (array $variables, string $name): bool => isset($kept[$name]) || $this->dependsOnRequest($statements, $variables, $shipped_code),
            ARRAY_FILTER_USE_BOTH
        );
        $followed = array_diff_key($parts, $kept);

        if ($followed === []) {
            return null;
        }

        if (! $this->isPlain($source)) {
            throw new RuntimeException('config/appprofile.php 里有 endif、endforeach、namespace、函数以外的 return 或者 PHP 之外的内容，看不准哪些能去掉，没有改动它');
        }

        $variables = array_merge(...array_values($followed));
        $remaining = $this->withoutShipped($statements, $variables, $shipped, $on_defaults);
        $shrunk = ($on_defaults ? '<?php' . PHP_EOL : $this->header()) . rtrim(implode(array_column($remaining, 'text'))) . PHP_EOL;

        if (! $this->isSame($statements, $remaining, $shrunk, $variables, $on_defaults ? null : $loaded)) {
            throw new RuntimeException('没能把 config/appprofile.php 收拾成只剩改动，没有改动它');
        }

        if (! copy($path, $path . '.bak') || file_put_contents($path, $shrunk) === false) {
            throw new RuntimeException('写不了 config/appprofile.php');
        }

        return ['followed' => array_keys($followed), 'kept' => array_keys($kept)];
    }

    /**
     * What config/appprofile.php has to be for the site to have these templates instead of what it has now.
     *
     * @param string $statements assign all variables of them
     */
    public function with(string $statements): string
    {
        $variables = array_column($this->statements('<?php ' . $statements), 'variable');
        $own = '';

        foreach ($this->statements($this->own()) as $statement) {
            if (! in_array($statement['variable'], $variables, true)) {
                $own .= $statement['text'];
            }
        }

        return ($own === '' ? $this->header() : '<?php' . PHP_EOL . $own . PHP_EOL) . PHP_EOL . $statements;
    }

    /**
     * Where the templates in $_ENV are not the default: a unified diff from the default to them.
     *
     * @return array<string, string> by part
     */
    public function differences(): array
    {
        $before = $_ENV;
        $this->load();
        $site = $_ENV;
        require $this->root . '/' . self::DEFAULTS;
        $default = $_ENV;
        $_ENV = $before;
        $differ = new Differ(new StrictUnifiedDiffOutputBuilder([
            'fromFile' => 'appprofile.example.php',
            'toFile' => 'appprofile.php',
        ]));
        $differences = [];

        foreach (self::PARTS as $name => $variables) {
            $variables = array_flip($variables);

            if (array_intersect_key($site, $variables) !== array_intersect_key($default, $variables)) {
                $differences[$name] = $differ->diff(
                    $this->toText(array_intersect_key($default, $variables)),
                    $this->toText(array_intersect_key($site, $variables))
                );
            }
        }

        return $differences;
    }

    /**
     * Run after an upgrade has replaced the files.
     *
     * @return list<string> the parts whose default is another one now, while the site keeps its own
     */
    public function missedUpdates(): array
    {
        $before = $this->evaluate($this->statements($this->shippedAt('ORIG_HEAD'))) ?? [];
        $after = $this->evaluate($this->statements($this->shippedAt('HEAD'))) ?? [];
        $own = $this->run($this->code($this->statements($this->own())))[0] ?? [];

        return array_keys(array_filter(self::PARTS, static function (array $variables) use ($before, $after, $own): bool {
            $variables = array_flip($variables);

            return $before !== []
                && array_intersect_key($own, $variables) !== []
                && array_intersect_key($before, $variables) !== array_intersect_key($after, $variables);
        }));
    }

    /**
     * In the Docker image config/appprofile.php is a link into the data volume, and nothing else in config/ can be written.
     */
    public function path(): string
    {
        return realpath($this->root . self::OWN) ?: $this->root . self::OWN;
    }

    private function load(): void
    {
        $_ENV = [...$_ENV, ...$this->parameters()];
        require is_file($this->root . self::OWN) ? $this->root . self::OWN : $this->root . '/' . self::DEFAULTS;
    }

    private function header(): string
    {
        return sprintf(self::HEADER, dirname($this->path()) === realpath($this->root . '/config')
            ? "__DIR__ . '/appprofile.example.php'"
            : var_export(realpath($this->root . '/' . self::DEFAULTS), true));
    }

    /**
     * The settings that the template files read, from $_ENV like in the days when .config.php held them.
     *
     * @return array<string, mixed>
     */
    private function parameters(): array
    {
        $parameters = ['jsdelivr_url' => Config::obtain('jsdelivr_url')];

        foreach (Config::shipped() as $item => $setting) {
            if ($setting['class'] === 'template') {
                $parameters[$item] = Config::obtain($item);
            }
        }

        return $parameters;
    }

    private function own(): string
    {
        return is_file($this->root . self::OWN) ? (string) file_get_contents($this->root . self::OWN) : '';
    }

    /**
     * @param array<mixed> $templates
     */
    private function toText(array $templates): string
    {
        return json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }

    /**
     * @return list<string>
     */
    private function shippedVersions(): array
    {
        $versions = glob($this->root . self::HISTORY . '/*.php');

        if ($versions !== false && $versions !== []) {
            return array_map(static fn (string $file): string => (string) file_get_contents($file), $versions);
        }

        exec('git -C ' . escapeshellarg($this->root) . ' log --format=%H -- ' . self::DEFAULTS . ' 2>/dev/null', $commits);

        return array_map($this->shippedAt(...), $commits);
    }

    private function shippedAt(string $commit): string
    {
        return (string) shell_exec(
            'git -C ' . escapeshellarg($this->root) . " show {$commit}:" . self::DEFAULTS . ' 2>/dev/null'
        );
    }

    /**
     * @return list<Statement>
     */
    private function statements(string $source): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->is([T_OPEN_TAG, T_INLINE_HTML])
        ));
        $statements = $open = [];
        $text = $code = '';
        $kind = null;

        foreach ($tokens as $index => $token) {
            if ($text === '' && $statements !== [] && $token->isIgnorable() && ! str_contains($token->text, "\n")) {
                $last = array_pop($statements);
                $statements[] = ['text' => $last['text'] . $token->text] + $last;
                continue;
            }

            if ($token->id === T_CLOSE_TAG) {
                $token = new PhpToken(ord(';'), PHP_EOL . ($code === '' ? '' : ';' . PHP_EOL));
            } elseif ($kind === null && $open === [] && ! $token->isIgnorable() && ! in_array($token->id, [T_ATTRIBUTE, ord(']')], true)) {
                $kind = $token->id;
            }

            $text .= $token->text;
            $code .= $token->isIgnorable() ? '' : trim($token->text, PHP_EOL);
            $closed = null;

            if (in_array($token->id, [ord('('), ord('['), ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
                $open[] = $token->id;
            } elseif (in_array($token->id, [ord(')'), ord(']'), ord('}')], true)) {
                $closed = array_pop($open);
            }

            if ($code !== '' && $open === [] && ($token->id === ord(';')
                || $closed === ord('{') && in_array($kind, [ord('{'), ...self::BLOCKS], true) && ! $this->goesOn($kind, $tokens, $index))
            ) {
                $statements[] = self::statement($text, $code);
                $text = $code = '';
                $kind = null;
            }
        }

        return trim($text) === '' ? $statements : [...$statements, self::statement($text, $code)];
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function goesOn(int $kind, array $tokens, int $index): bool
    {
        do {
            $index++;
        } while (isset($tokens[$index]) && $tokens[$index]->isIgnorable());

        return isset($tokens[$index]) && $tokens[$index]->is($kind === T_DO ? T_WHILE : self::NEXT_BLOCKS);
    }

    /**
     * @return Statement
     */
    private static function statement(string $text, string $code): array
    {
        preg_match('/^\$_ENV\[([\'"])(\w+)\1\]=(?!=)/', $code, $match);

        return ['text' => $text, 'code' => $code, 'variable' => $match[2] ?? null];
    }

    private function isPlain(string $source): bool
    {
        return ! $this->returnsEarly($source) && ! array_any(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => $token->is(self::UNSURE) || $token->id === T_INLINE_HTML && trim($token->text) !== ''
        );
    }

    private function returnsEarly(string $source): bool
    {
        $open = [];
        $has_body = false;

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is(self::BODIES) || $token->id === ord(';')) {
                $has_body = $token->id !== ord(';');
            } elseif ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $open[] = $has_body && $token->id === ord('{');
                $has_body = $has_body && $token->id !== ord('{');
            } elseif ($token->id === ord('}')) {
                array_pop($open);
            } elseif ($token->id === T_RETURN && ! in_array(true, $open, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Statement> $statements
     * @param list<string> $variables
     * @param list<string> $shipped
     */
    private function dependsOnRequest(array $statements, array $variables, array $shipped): bool
    {
        $parts = array_merge(...array_values(self::PARTS));
        $is_own = static fn (array $statement): bool => ! in_array($statement['code'], $shipped, true);
        $own = implode(array_column(array_filter(
            $statements,
            static fn (array $statement): bool => $is_own($statement) && ! in_array($statement['variable'], $parts, true)
        ), 'code'));
        preg_match_all('/\$(?!_[A-Z]+\b)\w+|\$_ENV\[.\w+.\](?=(?:\[[^\]]*\])*[-+.*\/%&|^?]{0,3}=(?![=>]))/', $own, $changed);

        return array_any($statements, function (array $statement) use ($variables, $is_own, $changed): bool {
            preg_match_all('/\$(?!_[A-Z]+\b)\w+|\$_ENV\[.(?!' . implode('|', $variables) . ')\w+.\]/', $statement['code'], $used);

            return in_array($statement['variable'], $variables, true)
                && ($is_own($statement) && $this->isRuntime($statement['text'])
                    || array_intersect(str_replace('"', "'", $used[0]), str_replace('"', "'", $changed[0])) !== []);
        });
    }

    private function isRuntime(string $assignment): bool
    {
        $found = array_filter(
            PhpToken::tokenize('<?php ' . $assignment),
            static fn (PhpToken $token): bool => $token->is(self::RUNTIME) || $token->id === ord('`')
                || $token->id === T_STRING && ! in_array(strtolower($token->text), ['true', 'false', 'null'], true)
        );

        return count($found) > 1;
    }

    /**
     * @param list<Statement> $before
     * @param list<Statement> $remaining
     * @param list<string> $followed
     * @param array<string, mixed>|null $loaded
     */
    private function isSame(array $before, array $remaining, string $shrunk, array $followed, ?array $loaded): bool
    {
        $defaults = $this->evaluate($this->statements((string) file_get_contents($this->root . '/' . self::DEFAULTS))) ?? [];
        $assign = static fn (string $variable): string => PHP_EOL . "\$_ENV['{$variable}'] = " . var_export($defaults[$variable] ?? null, true) . ';';
        $code = $loaded === null ? '' : implode(array_map($assign, array_keys(array_diff_key($defaults, $loaded))));

        foreach ($before as $statement) {
            $code .= in_array($statement['variable'], $followed, true) ? $assign($statement['variable']) : $statement['text'];
        }

        $strict = str_contains($code, self::STRICT) ? self::STRICT : '';
        [, $expected] = $this->run('<?php ' . $strict . str_replace(self::STRICT, '', $code));
        [, $actual] = $this->run($shrunk);

        if ($expected === null || $actual === null) {
            return false;
        }

        $gone = array_diff(array_column($before, 'variable'), array_column($remaining, 'variable'), array_keys($defaults));
        $expected = array_diff_key($expected, array_flip(array_filter($gone, is_string(...))));
        ksort($expected);
        ksort($actual);

        return $expected === $actual;
    }

    /**
     * @param list<Statement> $statements
     *
     * @return array<string, mixed>|null
     */
    private function evaluate(array $statements): ?array
    {
        $file = $this->temporary($this->code($statements));
        $env = $_ENV;
        $_ENV = [...$_ENV, ...$this->parameters()];
        // Old versions read settings that no longer exist.
        set_error_handler(static fn (): bool => true);

        try {
            return (static fn (): array => require $file)();
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
            $_ENV = $env;
            unlink($file);
        }
    }

    /**
     * @return array{array<string, mixed>|null, array<string, mixed>|null}
     */
    private function run(string $code): array
    {
        $file = $this->temporary($code);
        $result = $this->temporary('');

        try {
            $process = proc_open(
                [PHP_BINARY, '-r', self::RUN, '--', BASE_PATH, $file, $result],
                [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );

            if ($process === false) {
                return [null, null];
            }

            $env = array_diff_key([...$_ENV, ...$this->parameters()], array_flip(array_merge(...array_values(self::PARTS))));
            fwrite($pipes[0], serialize($env));
            fclose($pipes[0]);
            proc_close($process);
            $answer = (string) file_get_contents($result);
            [$returned, $loaded] = $answer === '' ? [null, null] : unserialize($answer);

            return [is_array($returned) ? $returned : null, $loaded];
        } catch (Throwable) {
            return [null, null];
        } finally {
            unlink($file);
            unlink($result);
        }
    }

    private function temporary(string $content): string
    {
        $file = tempnam(dirname($this->path()), 'appprofile');
        file_put_contents($file, $content);

        return $file;
    }

    /**
     * @param list<Statement> $statements
     */
    private function code(array $statements): string
    {
        $code = '<?php ';

        foreach ($statements as $statement) {
            $code .= $statement['text'];

            if ($statement['variable'] !== null) {
                $code .= PHP_EOL . "\$assigned_here['{$statement['variable']}'] = \$_ENV['{$statement['variable']}'];" . PHP_EOL;
            }
        }

        return $code . PHP_EOL . 'return $assigned_here ?? [];';
    }

    /**
     * @param list<Statement> $statements
     * @param list<string> $followed
     * @param list<string> $shipped
     *
     * @return list<Statement>
     */
    private function withoutShipped(array $statements, array $followed, array $shipped, bool $on_defaults): array
    {
        $kept = [];
        $variables = static fn (string $code): array => preg_match_all('/\$(?!_ENV\b|_SERVER\b|_GET\b)\w+/', $code, $match) > 0 ? $match[0] : [];

        foreach ($statements as $index => $statement) {
            if (! $on_defaults && $statement['code'] === self::STRICT) {
                $statement['text'] = trim(str_replace(self::STRICT, '', $statement['text']));
                $statement['text'] = $statement['text'] === '' ? '' : $statement['text'] . PHP_EOL;
                $kept[$index] = $statement;
            } elseif (! in_array($statement['variable'], $followed, true)
                && ($statement['code'] === self::STRICT || in_array($statement['variable'], array_merge(...array_values(self::PARTS)), true)
                    || ! in_array(trim($statement['text']), $shipped, true))
            ) {
                $kept[$index] = $statement;
            }
        }

        do {
            $count = count($kept);
            $used = $variables(implode(array_column($kept, 'code')));

            foreach ($statements as $index => $statement) {
                if ($statement['variable'] === null && array_intersect($variables($statement['code']), $used) !== []) {
                    $kept[$index] ??= $statement;
                }
            }
        } while (count($kept) > $count);

        ksort($kept);

        foreach ($kept as $index => $statement) {
            if ($index > 0 && ! isset($kept[$index - 1]) && preg_match('/^\R/', $statement['text']) !== 1) {
                $kept[$index]['text'] = PHP_EOL . $statement['text'];
            }
        }

        return array_values($kept);
    }
}
