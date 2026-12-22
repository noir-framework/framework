<?php

declare(strict_types=1);

namespace Noirapi\Lib\LatteLint;

use Latte\Compiler\Node;
use Latte\Compiler\Nodes\Php\Expression\AssignNode;
use Latte\Compiler\Nodes\Php\Expression\VariableNode;
use Latte\Compiler\Nodes\TemplateNode;
use Latte\Compiler\NodeTraverser;
use Latte\Essential\Nodes\CaptureNode;
use Latte\Essential\Nodes\ForeachNode;
use Latte\Essential\Nodes\ForNode;
use Latte\Essential\Nodes\ParametersNode;
use Latte\Essential\Nodes\VarNode;
use Latte\Extension;
use Override;
use stdClass;

use function is_string;
use function str_starts_with;

/**
 * Latte compiler extension that collects variable usage and local declarations from the AST.
 * Used to detect variables used in templates without a matching {varType} declaration.
 *
 * Declared locally for the whole template: {var}, {foreach}, {for}, {capture} and {parameters}
 * variables, and those assigned to in an expression. The parameters of a closure, an arrow function or a {define} are scoped to their own
 * body, see BlockScopes.
 */
class VarUsageCollector extends Extension
{
    /** @var array<string, int>  varName => first-use line */
    public array $usedVars = [];

    /** @var array<string, int>  varName => declaration line (from {var}, {foreach}, etc.) */
    public array $localVars = [];

    /** fast lookup set during traversal */
    private array $localVarSet = [];

    private BlockScopes $scopes;

    public function __construct()
    {
        $this->scopes = new BlockScopes();
    }

    /**
     */
    public function reset(): void
    {
        $this->usedVars = [];
        $this->localVars = [];
        $this->localVarSet = [];
        $this->scopes->reset();
    }

    /**
     * @return array<string, callable(TemplateNode): (void|stdClass)>
     *
     * @psalm-mutation-free
     */
    #[Override]
    public function getPasses(): array
    {
        return ['lintVarUsage' => $this->collectPass(...)];
    }

    private function collectPass(TemplateNode $node): void
    {
        $this->scopes->learnIncludes($node);
        new NodeTraverser()->traverse($node, $this->enter(...), $this->scopes->leave(...));
    }

    /**
     */
    private function enter(Node $node): void
    {
        $this->scopes->enter($node);

        match (true) {
            $node instanceof ForeachNode => $this->enterForeach($node),
            $node instanceof VarNode => $this->enterVar($node),
            $node instanceof ParametersNode => $this->enterParameters($node),
            $node instanceof ForNode => $this->enterFor($node),
            $node instanceof CaptureNode => $this->enterCapture($node),
            $node instanceof AssignNode => $this->declareTarget($node->var, $node->position->line ?? 0),
            $node instanceof VariableNode => $this->enterVariable($node),
            default => null,
        };
    }

    /**
     * @psalm-external-mutation-free
     */
    private function enterForeach(ForeachNode $node): void
    {
        // Declare loop variables BEFORE their VariableNode children are traversed
        if ($node->key instanceof VariableNode && is_string($node->key->name)) {
            $this->declareLocal($node->key->name, $node->position->line ?? 0);
        }
        $this->declareTarget($node->value, $node->position->line ?? 0);
    }

    /**
     * @psalm-external-mutation-free
     */
    private function declareTarget(Node $target, int $line): void
    {
        foreach (AssignTarget::names($target) as $name) {
            $this->declareLocal($name, $line);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function enterVar(VarNode $node): void
    {
        foreach ($node->assignments as $assign) {
            if ($assign->var instanceof VariableNode && is_string($assign->var->name)) {
                $this->declareLocal($assign->var->name, $node->position->line ?? 0);
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function enterParameters(ParametersNode $node): void
    {
        foreach ($node->parameters as $param) {
            if (is_string($param->var->name)) {
                $this->declareLocal($param->var->name, $node->position->line ?? 0);
            }
        }
    }

    /**
     * {for $i = 0; $i < 10; $i++} — declare vars from init expressions.
     *
     * @psalm-external-mutation-free
     */
    private function enterFor(ForNode $node): void
    {
        foreach ($node->init as $init) {
            if (
                $init instanceof AssignNode
                && $init->var instanceof VariableNode
                && is_string($init->var->name)
            ) {
                $this->declareLocal($init->var->name, $node->position->line ?? 0);
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function enterCapture(CaptureNode $node): void
    {
        if ($node->variable instanceof VariableNode && is_string($node->variable->name)) {
            $this->declareLocal($node->variable->name, $node->position->line ?? 0);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function enterVariable(VariableNode $node): void
    {
        if (! is_string($node->name)) {
            return;
        }

        $name = $node->name;
        // Skip Latte-internal variables (prefixed with Unicode ʟ)
        if ($name === 'this' || str_starts_with($name, 'ʟ')) {
            return;
        }

        // a parameter of a closure or {define} body around this use is not the template variable
        if ($this->scopes->isParameter($name)) {
            return;
        }

        if (! isset($this->localVarSet[$name]) && ! isset($this->usedVars[$name])) {
            $this->usedVars[$name] = $node->position->line ?? 0;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function declareLocal(string $name, int $line): void
    {
        if (! isset($this->localVars[$name])) {
            $this->localVars[$name] = $line;
        }
        $this->localVarSet[$name] = true;
    }
}
