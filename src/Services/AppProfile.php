<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use PhpToken;
use RuntimeException;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;
use Throwable;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function copy;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function in_array;
use function is_file;
use function json_encode;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function shell_exec;
use function str_contains;
use function tempnam;
use function trim;
use function unlink;
use const BASE_PATH;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;

/**
 * The subscription templates: the defaults of config/appprofile.example.php, and what a site changes in config/appprofile.php.
 *
 * A statement of such a file comes with the $_ENV key that it assigns, if it does.
 *
 * @phpstan-type Statement array{text: string, variable: string|null}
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
    private const HEADER = <<<'PHP'
<?php

declare(strict_types=1);

// 订阅模板。默认模板在 appprofile.example.php，随升级更新；这里只写要改的部分，例如：
// $_ENV['Clash_Config']['port'] = 7890;
// array_unshift($_ENV['Clash_Group_Config']['rules'], 'DOMAIN-SUFFIX,example.com,🎯 Direct');

require __DIR__ . '/appprofile.example.php';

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
     * Sites used to have a full copy of the defaults, which no upgrade reached. This takes out of such a copy what the
     * site never changed: the parts that are the same in any version in its git history.
     *
     * @return array{followed: list<string>, kept: list<string>}|null null if nothing was taken out
     *
     * @throws RuntimeException
     */
    public function shrink(): ?array
    {
        $path = $this->root . self::OWN;
        $source = $this->own();

        if ($source === '' || str_contains($source, 'appprofile.example.php')) {
            return null;
        }

        $statements = $this->statements($source);
        $site = $this->evaluate($statements)
            ?? throw new RuntimeException('config/appprofile.php 运行出错，没有改动它');
        $kept = self::PARTS;
        $shipped = [];

        foreach ($this->shippedVersions() as $version) {
            $version = $this->statements($version);
            $values = $this->evaluate($version) ?? [];
            $shipped = [...$shipped, ...array_map(static fn (array $statement): string => trim($statement['text']), $version)];

            foreach ($kept as $name => $variables) {
                $own = array_intersect_key($site, array_flip($variables));

                if ($own === [] || $own === array_intersect_key($values, array_flip($variables))) {
                    unset($kept[$name]);
                }
            }
        }

        $followed = array_diff_key(self::PARTS, $kept);

        if ($followed === []) {
            return null;
        }

        $variables = array_merge([], ...array_values($kept));
        $shrunk = self::HEADER
            . $this->withoutShipped($statements, array_merge(...array_values($followed)), $variables, $shipped);
        $own = array_intersect_key($site, array_flip($variables));

        if (array_intersect_key($this->evaluate($this->statements($shrunk)) ?? [], $own) !== $own) {
            throw new RuntimeException('没能把 config/appprofile.php 收拾成只剩改动，没有改动它');
        }

        if (! copy($path, $path . '.bak') || file_put_contents($path, $shrunk) === false) {
            throw new RuntimeException('写不了 config/appprofile.php');
        }

        return ['followed' => array_keys($followed), 'kept' => array_keys($kept)];
    }

    /**
     * What config/appprofile.php has to be for the site to have these Clash templates instead of what it has now.
     *
     * @param string $statements assign all variables of them
     */
    public function withClash(string $statements): string
    {
        $variables = [...self::PARTS['Clash'], ...self::PARTS['Clash 分组与规则']];
        $own = '';

        foreach ($this->statements($this->own()) as $statement) {
            if (! in_array($statement['variable'], $variables, true)) {
                $own .= $statement['text'];
            }
        }

        return ($own === '' ? self::HEADER : '<?php' . PHP_EOL . $own . PHP_EOL) . PHP_EOL . $statements;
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
        $own = $this->evaluate($this->statements($this->own())) ?? [];

        return array_keys(array_filter(self::PARTS, static function (array $variables) use ($before, $after, $own): bool {
            $variables = array_flip($variables);

            return $before !== []
                && array_intersect_key($own, $variables) !== []
                && array_intersect_key($before, $variables) !== array_intersect_key($after, $variables);
        }));
    }

    private function load(): void
    {
        $_ENV = [...$_ENV, ...$this->parameters()];
        require is_file($this->root . self::OWN) ? $this->root . self::OWN : $this->root . '/' . self::DEFAULTS;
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
        $statements = [];
        $text = $code = '';
        $depth = 0;

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is([T_OPEN_TAG, T_CLOSE_TAG])) {
                continue;
            }

            $text .= $token->text;
            $code .= $token->isIgnorable() ? '' : $token->text;
            $depth += match (true) {
                $token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE]) => 1,
                $token->is([')', ']', '}']) => -1,
                default => 0,
            };

            if ($depth === 0 && $token->is(';')) {
                preg_match('/^\$_ENV\[\'(\w+)\'\]=(?!=)/', $code, $match);
                $statements[] = ['text' => $text, 'variable' => $match[1] ?? null];
                $text = $code = '';
            }
        }

        return $statements;
    }

    /**
     * @param list<Statement> $statements
     *
     * @return array<string, mixed>|null what each assignment set, null if the code fails
     */
    private function evaluate(array $statements): ?array
    {
        $code = '<?php ';

        foreach ($statements as $statement) {
            $code .= $statement['text'] . PHP_EOL;

            if ($statement['variable'] !== null) {
                $code .= "\$set['{$statement['variable']}'] = \$_ENV['{$statement['variable']}'];" . PHP_EOL;
            }
        }

        $file = tempnam($this->root . '/config', 'appprofile');
        file_put_contents($file, $code . 'return $set ?? [];');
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
     * @param list<Statement> $statements
     * @param list<string> $followed variables that get their default back
     * @param list<string> $kept variables that stay as the site has them
     * @param list<string> $shipped texts of all statements that ever were part of the defaults
     */
    private function withoutShipped(array $statements, array $followed, array $kept, array $shipped): string
    {
        $own = '';

        foreach ($statements as $statement) {
            if (in_array($statement['variable'], $kept)
                || ! in_array($statement['variable'], $followed) && ! in_array(trim($statement['text']), $shipped)
            ) {
                $own .= $statement['text'];
            }
        }

        foreach ($statements as $statement) {
            if (preg_match('/^(\$\w+)\s*=(?!=)/m', $statement['text'], $match) === 1
                && $match[1] !== '$_ENV'
                && str_contains($own, $match[1])
                && ! str_contains($own, $statement['text'])
            ) {
                $own = $statement['text'] . $own;
            }
        }

        return $own === '' ? '' : $own . PHP_EOL;
    }
}
