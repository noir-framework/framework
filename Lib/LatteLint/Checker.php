<?php

declare(strict_types=1);

namespace Noirapi\Lib\LatteLint;

use Latte\SecurityViolationException;
use Noirapi\Lib\Controller;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_diff;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function file_get_contents;
use function implode;
use function strlen;
use function preg_match;
use function preg_match_all;
use function realpath;
use function sort;
use function str_starts_with;
use function substr;
use function ucfirst;

/**
 * Main orchestrator: scans a views directory, runs all checks, and returns a combined result.
 */
class Checker
{
    private TemplateChecker $templateChecker;
    private ControllerAnalyzer $controllerAnalyzer;
    private BaseVarAnalyzer $baseVarAnalyzer;
    private RegistrationAnalyzer $registrations;
    private VarUsageCollector $collector;
    private readonly string $libDir;

    /** @var array<string, TemplateChecker> Template checkers keyed by the app functions/filters they know. */
    private array $checkers = [];

    /** @var string[] SYSTEM_VARS plus vars discovered via BaseVarAnalyzer, resolved once per run() */
    private array $globalVars = [];

    /**
     * @param string $viewsDir        Absolute path to the views directory.
     * @param string $layoutsDir      Absolute path to the layouts directory.
     * @param string $controllersDir  Absolute path to the controllers directory.
     * @param bool   $controllerCheck Whether to run the controller ↔ template variable check.
     * @param string|null $libDir     Application lib directory with Functions.php, Filters.php and Macros.php
     *                                (default: "lib" next to the controllers directory).
     */
    public function __construct(
        private readonly string $viewsDir,
        private readonly string $layoutsDir,
        private readonly string $controllersDir,
        private readonly bool $controllerCheck = true,
        ?string $libDir = null,
    ) {
        $this->libDir = $libDir ?? dirname($controllersDir) . '/lib';
        $this->collector = new VarUsageCollector();
        $engine = EngineFactory::create($this->collector);

        $this->templateChecker = new TemplateChecker($engine, $this->collector);
        $this->controllerAnalyzer = new ControllerAnalyzer();
        $this->baseVarAnalyzer = new BaseVarAnalyzer();
        $this->registrations = new RegistrationAnalyzer();
    }

    /**
     * @throws SecurityViolationException
     */
    public function run(): CheckResult
    {
        $result = new CheckResult();

        // Pre-build includes map for partials: partial file => vars passed by parents
        $parentVarMap = $this->buildParentVarMap();

        // Analyze controllers once; the registration lookup needs them even without the variable check
        $analyzed = $this->controllerAnalyzer->analyze($this->controllersDir);
        $controllerMap = $this->controllerCheck ? $analyzed : [];

        // Latte functions/filters the app registers (app/lib, base controllers, the controller itself)
        $this->prepareRegistrations($analyzed);

        // Vars every controller's base class(es) inject into every view (e.g. App\Site's
        // addParam('user', ...)), resolved via the real class hierarchy - not tied to any
        // one controller/template, so used for both layouts and regular templates alike.
        $this->globalVars = self::SYSTEM_VARS;
        foreach (array_keys($controllerMap) as $shortName) {
            $fqcn = $this->controllerAnalyzer->getFqcn($shortName);
            if ($fqcn !== null) {
                $this->globalVars = [...$this->globalVars, ...$this->baseVarAnalyzer->analyze($fqcn, Controller::class)];
            }
        }
        $this->globalVars = array_values(array_unique($this->globalVars));
        $this->templateChecker->setGlobalVars($this->globalVars);

        // Collect all template files
        $files = $this->findTemplates($this->viewsDir);
        $files = array_merge($files, $this->findTemplates($this->layoutsDir));

        foreach ($files as $file) {
            $baseName = basename($file, '.latte');
            $isPartial = str_starts_with($baseName, '_');
            $parentVars = $parentVarMap[realpath($file)] ?? [];

            // Template syntax + varType completeness check
            $checker = $this->checkerFor($file, $isPartial);
            $result->merge($checker->check($file, $isPartial, $parentVars));

            // Controller ↔ template variable match check (skip partials and layouts)
            if ($this->controllerCheck && ! $isPartial && str_starts_with($file, $this->viewsDir)) {
                $result->merge($this->checkControllerMatch($file, $controllerMap));
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, string[]>> $analyzed Controller map from ControllerAnalyzer.
     */
    private function prepareRegistrations(array $analyzed): void
    {
        $controllers = [];
        foreach (array_keys($analyzed) as $shortName) {
            $fqcn = $this->controllerAnalyzer->getFqcn($shortName);
            if ($fqcn !== null) {
                $controllers[$shortName] = $fqcn;
            }
        }

        $this->registrations->prepare($this->libDir, $controllers, Controller::class);
        $this->checkers = [];
    }

    /**
     * The template checker whose engine knows the functions and filters registered for this template:
     * a view by its controller (and the method that renders it), a layout or partial by everything.
     */
    private function checkerFor(string $file, bool $isPartial): TemplateChecker
    {
        $known = $this->registrations->forShared();

        $isView = ! $isPartial && str_starts_with($file, $this->viewsDir);

        if ($isView && preg_match('#^([^/]+)/([^/]+)\.latte$#', substr($file, strlen($this->viewsDir) + 1), $parts) === 1) {
            $methods = $this->controllerAnalyzer->getTemplateMethods()[ucfirst($parts[1])][$parts[2]] ?? [];
            $known = $this->registrations->forTemplate($parts[1], $methods);
        }

        if ($known['functions'] === [] && $known['filters'] === []) {
            return $this->templateChecker;
        }

        $key = implode(',', $known['functions']) . '|' . implode(',', $known['filters']);

        if (! isset($this->checkers[$key])) {
            $engine = EngineFactory::create(
                $this->collector,
                array_fill_keys($known['functions'], static fn (): mixed => null),
                array_fill_keys($known['filters'], static fn (mixed $value): mixed => $value),
            );
            $checker = new TemplateChecker($engine, $this->collector);
            $checker->setGlobalVars($this->globalVars);
            $this->checkers[$key] = $checker;
        }

        return $this->checkers[$key];
    }

    /**
     * Builds a map of a partial file → list of variable names that parent templates provide.
     * When a template uses {include '_partial'} without extra args, all parent vars are forwarded.
     * We collect any explicitly named vars from {include '_partial', key: $val, ...} Forms too.
     *
     * @return array<string, string[]>  [partialAbsPath => varNames[]]
     */
    private function buildParentVarMap(): array
    {
        $map = [];
        // Layouts include partials too (e.g. default.latte's {include _theme_select.latte}),
        // so they need to be scanned for parent-var-forwarding just like views.
        $files = array_merge($this->findTemplates($this->viewsDir), $this->findTemplates($this->layoutsDir));

        foreach ($files as $file) {
            $source = file_get_contents($file);
            if ($source === false) {
                continue;
            }

            // {include '_name'}, {include "_name"}, {include _name.latte}, each with an optional `file` before it, and
            // renderTemplate('_name', [...]); the rest of the tag has the named arguments
            preg_match_all(
                '/(?:\{include\s+(?:file\s+)?|renderTemplate\s*\(\s*)(?|\'([^\']+)\'|"([^"]+)"|([\w.\/-]+))([^}]*)/',
                $source,
                $includes,
                PREG_SET_ORDER,
            );

            // Get the {varType} declared vars of this parent template
            $parentDeclared = array_keys($this->templateChecker->extractVarTypeDeclarations($source));

            foreach ($includes as $inc) {
                $includedName = $inc[1];
                $includedFile = $this->resolveInclude($file, $includedName);
                if ($includedFile === null) {
                    continue;
                }

                if (! isset($map[$includedFile])) {
                    $map[$includedFile] = [];
                }
                // Parent forwards all its own declared vars to the partial, and passes the named ones
                $map[$includedFile] = array_values(array_unique(
                    array_merge($map[$includedFile], $parentDeclared, $this->argumentNames($inc[2]))
                ));
            }
        }

        return $map;
    }

    /**
     * The names in `, item: $x, 'other' => $y`.
     *
     * @return list<string>
     */
    private function argumentNames(string $arguments): array
    {
        preg_match_all('/(?|[\s,]([A-Za-z_]\w*)\s*:(?!:)|[\'"](\w+)[\'"]\s*=>)/', $arguments, $names);

        return $names[1];
    }

    /**
     * Resolves an include path relative to the including template.
     */
    private function resolveInclude(string $parentFile, string $includedName): ?string
    {
        $dir = dirname($parentFile);

        // Bare name like '_partial' → look in same directory
        $candidates = [
            $dir . '/' . $includedName . '.latte',
            $dir . '/' . $includedName,
            $this->viewsDir . '/' . $includedName . '.latte',
            $this->layoutsDir . '/' . $includedName . '.latte',
        ];

        $file = array_find($candidates, fn ($path) => is_file($path));

        // without the .. of '../shared/_row', so the template is found by its path
        return $file === null ? null : (realpath($file) ?: $file);
    }

    /**
     * Variables always injected by View — never appear in controller display() calls.
     * These should be excluded from the "template declares but controller doesn't pass" check.
     * (Vars injected by base controllers like App\Site's addParam('user', ...) are added to
     * this at runtime by BaseVarAnalyzer — see $globalVars.)
     */
    private const array SYSTEM_VARS = ['layout', 'request', 'template', 'message', 'nonce', 'languages'];

    /**
     * Checks that the variables a controller method passes to display() match
     * the {varType} declarations in the corresponding template.
     *
     * @param array<string, array<string, string[]>> $controllerMap
     */
    private function checkControllerMatch(string $file, array $controllerMap): CheckResult
    {
        $result = new CheckResult();

        // Derive controller name and template name from the file path
        // e.g., /app/views/deliveries/index.latte → controller=Deliveries, template=index
        $relative = substr($file, strlen($this->viewsDir) + 1); // deliveries/index.latte
        if (preg_match('#^([^/]+)/([^/]+)\.latte$#', $relative, $parts) !== 1) {
            return $result;
        }

        $controllerName = ucfirst($parts[1]);  // deliveries → Deliveries
        $templateName = $parts[2];           // index

        if (! isset($controllerMap[$controllerName][$templateName])) {
            return $result;
        }

        $controllerVars = $controllerMap[$controllerName][$templateName];

        // Get template's declared vars
        $source = file_get_contents($file);
        if ($source === false) {
            return $result;
        }
        $templateVars = array_keys($this->templateChecker->extractVarTypeDeclarations($source));

        // Variables the controller passes, but the template never declares with {varType}
        foreach (array_diff($controllerVars, $templateVars, [ControllerAnalyzer::MORE]) as $var) {
            $result->warning($file, 0, "Controller passes '\$$var' but template has no {varType} for it");
        }

        foreach ($this->neverPassed($controllerName, $templateVars, $controllerVars) as $var) {
            $result->warning($file, 0, "Template declares {varType} for '\$$var' but controller does not pass it");
        }

        return $result;
    }

    /**
     * Variables the template declares with {varType} but the controller never passes, without the system vars always
     * injected by View and those injected by base controllers or the controller's own addParam(). None when the
     * controller passes more than its source shows.
     *
     * @param array<array-key, string> $templateVars
     * @param array<array-key, string> $controllerVars
     * @return array<array-key, string>
     */
    private function neverPassed(string $controllerName, array $templateVars, array $controllerVars): array
    {
        if (in_array(ControllerAnalyzer::MORE, $controllerVars, true)) {
            return [];
        }
        $fqcn = $this->controllerAnalyzer->getFqcn($controllerName);
        $added = $fqcn === null ? [] : $this->baseVarAnalyzer->ownVars($fqcn);

        return array_diff($templateVars, $controllerVars, $this->globalVars, $added);
    }

    /**
     * Every template under $dir, at any depth.
     *
     * @return list<string>
     */
    private function findTemplates(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'latte') {
                $files[] = $item->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
