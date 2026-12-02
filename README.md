# phpstan-type-trace

Ask PHPStan where a type came from, instead of guessing from the code.

🌐 **[Live examples →](https://kayw-geek.github.io/phpstan-type-trace/)** read 5 real chains in 10 seconds, no install.

PHPStan says:

```
app/Services/InvoiceService.php:11  Cannot access property $currency on App\Models\Customer|null.
```

The line is:

```php
return $order->customer->currency;
```

**Reading the code**, nothing here says where the `null` comes from. The usual agent fix is `$order->customer?->currency` or an `assert()`. The error goes away, nobody checks whether an order can really lack a customer, and every other place that reads `$order->customer` gets the same patch.

**Asking PHPStan:**

```
$ phpstan-trace inspect app/Services/InvoiceService.php:11 'order->customer'

  L11  read  App\Models\Customer|null  @property-read App\Models\Order::$customer at app/Models/Order.php:8
```

The `|null` is written on one line, `Order.php:8`. If every order has a customer (`customer_id` is `NOT NULL`), that declaration is the bug: fix it once and every error it caused goes away. If not, the null is real, and you handle it on purpose.

|  | Reading the code | With `phpstan-trace` |
|---|---|---|
| Where the type comes from | A guess | PHPStan's own answer, with file and line |
| Typical fix | `?->` or `assert()` at each call site | The one line that's actually wrong |

## What a chain tells you

Each event is a point where PHPStan's type for the variable was set or changed, with the type at that point:

- **Where it was set:** `param`, `assign`, `assign-op`, `foreach`, `array-write`, `assign-ref`.
- **Where it was narrowed, and by what:** `narrow` with the guard, e.g. `$x !== null`, `$x instanceof Foo`, `Assert::notNull($x)`.
- **Where the type is declared:** `decl` points at the `@property-read` line, native property or method signature that produced a `Foo|null`.
- **Which extension shaped it:** `via` names a larastan, webmozart/assert or other extension behind a type you didn't expect.
- **When a `@var` overrode inference:** `phpdoc-var`.
- **What a call returned:** `call`, for an argument-less call that is dereferenced, like the `$request->user()` in `$request->user()->id`.

![A longer chain from real larastan code](docs/hero.png)

## Install

The CLI needs nothing in your project, only PHPStan 2.x already set up there:

```bash
composer global require kayw-geek/phpstan-type-trace
```

Put Composer's global bin directory on your `PATH` (`composer global config bin-dir --absolute` prints it). In a project, `phpstan-trace` runs the project's own `vendor/bin/phpstan` with its config, and loads the extension from the global install.

Then teach your agent to use it (next section).

## Use it with AI agents

The bundled skill, [`skills/phpstan-trace/SKILL.md`](skills/phpstan-trace/SKILL.md), tells an agent when a trace is worth running, how to read the chain, and how to explain a whole baseline in one run.

- Agents that read Agent Skills (Claude Code, Codex, Cursor and the others the [`skills`](https://github.com/vercel-labs/skills) CLI supports):

  ```bash
  npx skills add kayw-geek/phpstan-type-trace
  ```

- Claude Code, as a plugin:

  ```
  /plugin marketplace add kayw-geek/phpstan-type-trace
  /plugin install phpstan-type-trace@kayw-geek
  ```

- Any other agent: add this to its instructions file (`AGENTS.md`, `CLAUDE.md`, ...):

  ```markdown
  For a PHPStan type error whose cause the source doesn't show, run
  `phpstan-trace inspect <file>:<line> <var> --json` and fix where the chain shows
  the wrong type entering. For many errors (e.g. a baseline), run
  `phpstan-trace explain <paths> --identifier=<regex> --no-ignore --json`.
  ```

## CLI

**One variable at one line:**

```bash
phpstan-trace inspect app/Services/InvoiceService.php:11 'order->customer'
phpstan-trace inspect app/Services/InvoiceService.php:11   # no variable: picks the only one, or lists them
```

The variable is optional: if only one is tracked at that line it's picked, otherwise the candidates are listed.

**Every error in one phpstan run** (e.g. to work through a baseline):

```bash
phpstan-trace explain app/Http --identifier=nonObject --no-ignore
```

For each error it prints the chain of the variable whose type the message names (the `Customer|null` above). `--no-ignore` drops `ignoreErrors` and baselines, so errors a baseline hides are explained too.

| Option | |
|---|---|
| `--json` | Machine-readable output for agents and tools. Versioned schema: [`docs/json-api.md`](docs/json-api.md). |
| `--identifier=REGEX` | `explain` only: keep errors whose identifier matches. |
| `--no-ignore` | `explain` only: ignore the config's `ignoreErrors` and baselines. |
| `--memory-limit=2G` | Passed to phpstan. |
| `--configuration=PATH` | Project phpstan config, if not `phpstan.neon(.dist)` / `phpstan.dist.neon`. |
| `--phpstan=PATH` | phpstan binary, if not `vendor/bin/phpstan`. |

Run it where you run phpstan: same directory and env vars, inside the container if phpstan only works there.

## Use it in PhpStorm

[![JetBrains Plugin](https://img.shields.io/jetbrains/plugin/v/31962-phpstan-type-trace?label=PhpStorm%20plugin)](https://plugins.jetbrains.com/plugin/31962-phpstan-type-trace)

Put the caret on a variable and run **Trace Type at Caret**: the chain opens in a tool window with clickable lines and `via` pills. The plugin runs this CLI from your project's `vendor/`, so it needs the per-project install below.

## Per-project install

Needed for the PhpStorm plugin and for `traceType()` markers:

```bash
composer require --dev kayw-geek/phpstan-type-trace
```

It registers itself through [phpstan/extension-installer](https://github.com/phpstan/extension-installer); without it, include `vendor/kayw-geek/phpstan-type-trace/extension.neon` in `phpstan.neon`. The CLI is then `./vendor/bin/phpstan-trace`.

<details>
<summary><strong><code>traceType()</code> markers</strong></summary>

Call `traceType($var)` anywhere and run `vendor/bin/phpstan analyse` as usual; the chain shows up as a phpstan error at that line.

```php
function compute(?float $discount = null): float
{
    $discount ??= 0.1;
    traceType($discount, 'after ??=');
    return 1 - $discount;
}
```

```
  5      Type chain for $discount in compute — after ??=
           L3   param      float|null
           L4   assign-op  float
```

`traceType(mixed $value, ?string $reason = null): void` is a runtime no-op, so a stray call does nothing in production. `$value` is a variable, property fetch or static property; for other expressions only the type at that point is printed.

</details>

<details>
<summary><strong>Reference: events, <code>via</code>, limitations, internals</strong></summary>

### Events

| Source                    | Origin        | Example                                  | `via` |
| ------------------------- | ------------- | ---------------------------------------- | :---: |
| Function/method params    | `param`       | `function f(int $x)`                     |       |
| Closure / arrow-fn params | `param`       | `fn(int $x) => ...`                      |       |
| Variable assignment       | `assign`      | `$x = 5;`                                | ✓     |
| Compound assignment       | `assign-op`   | `$x += 1; $x ??= 'def';`                 | ✓     |
| Reference assignment      | `assign-ref`  | `$x = &$other;`                          |       |
| Array write               | `array-write` | `$x[] = 'y'; $x['k'] = $v;`              |       |
| Foreach binding           | `foreach`     | `foreach ($xs as $k => $x)`              | ✓     |
| `@var` override           | `phpdoc-var`  | `/** @var Foo $x */`                     |       |
| Property fetch            | `read`        | `$this->foo`, `$this->user()->name`      | ✓     |
| Static property fetch     | `read`        | `Foo::$bar`                              | ✓     |
| Dereferenced call result  | `call`        | `$request->user()->id`, `auth()->user()` | ✓     |
| Variable read             | `read`        | bare `$x` usage                          |       |
| If / ternary narrowing    | `narrow`      | `if (is_string($x))`, `$x ?? 'd'`, etc.  | ✓     |

Same-line events are ordered by source position, so an inline ternary reads cause then effect.

### `via`

The short class name of a third-party PHPStan extension that shaped the type: dynamic return type extensions on assigns, type-specifying extensions on narrows, properties class reflection extensions on reads. Official add-ons under the `PHPStan\` namespace (e.g. `phpstan/phpstan-webmozart-assert`) count as third-party; only `phpstan/phpstan` core is filtered out.

Not attributed: a type-specifying call used as a bare statement (`Assert::notNull($x);` outside an `if` or ternary).

### Limitations

- Loops report the post-fixpoint type, not per-iteration deltas.
- Closures inside the same function share one bucket, so same-named variables in sibling closures may collide.
- Values aren't followed across function boundaries; `decl` points at the callee's signature instead.
- Only argument-less calls can be part of a path (`$this->user()->name`, `auth()->user()`, not `find(1)->name`).
- Ref-aliases (`$alias = &$x; $alias[] = 'y';`) show only the snapshot at the call.

### How it works

Collectors (one per event kind) record every relevant node with its file, function, variable path, line, position, type and origin. The CLI runs phpstan with its own `--error-format=typetrace`, which joins the collected data into chains per function and variable and prints them as JSON with the run's errors; `inspect` and `explain` pick from that. `traceType()` uses a rule on `CollectedDataNode` that builds the same chains and reports them as errors.

</details>

## License

MIT
