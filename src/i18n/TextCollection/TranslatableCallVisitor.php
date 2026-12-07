<?php

namespace SilverStripe\i18n\TextCollection;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use SilverStripe\i18n\i18n;

/**
 * Finds calls to _t() and i18n::_t() in a PHP syntax tree, and gets the key, default and comment
 * of each call where these can be resolved without running the code.
 *
 * Must run after a NameResolver, so that class names are fully qualified.
 *
 * @internal
 */
final class TranslatableCallVisitor extends NodeVisitorAbstract
{
    /**
     * Resolved calls, each with "key", "default" and "comment" values.
     * The default and comment are null when they cannot be resolved.
     */
    private array $calls = [];

    /**
     * Class-like declarations that contain the current node, innermost last.
     * Each item has "name" (null for anonymous classes) and "isTrait".
     */
    private array $classStack = [];

    /**
     * String variables for each function scope that contains the current node, innermost last.
     */
    private array $variableScopes = [[]];

    private ConstExprEvaluator $evaluator;

    public function __construct()
    {
        $this->evaluator = new ConstExprEvaluator(function (Expr $expr) {
            return $this->evaluateFallback($expr);
        });
    }

    public function getCalls(): array
    {
        return $this->calls;
    }

    public function beforeTraverse(array $nodes)
    {
        $this->calls = [];
        $this->classStack = [];
        $this->variableScopes = [[]];
        return null;
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->classStack[] = [
                'name' => $node->namespacedName?->toString(),
                'isTrait' => $node instanceof Stmt\Trait_,
            ];
            return null;
        }
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) {
            $this->variableScopes[] = [];
            return null;
        }
        if ($node instanceof Expr\Closure) {
            // Closures only get the variables they import with "use"
            $parentScope = end($this->variableScopes);
            $scope = [];
            foreach ($node->uses as $use) {
                $name = $use->var->name;
                if (is_string($name) && array_key_exists($name, $parentScope)) {
                    $scope[$name] = $parentScope[$name];
                }
            }
            $this->variableScopes[] = $scope;
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classStack);
            return null;
        }
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod || $node instanceof Expr\Closure) {
            array_pop($this->variableScopes);
            return null;
        }
        if ($node instanceof Expr\Assign) {
            $this->trackAssignment($node->var, $node->expr, false);
            return null;
        }
        if ($node instanceof Expr\AssignOp\Concat) {
            $this->trackAssignment($node->var, $node->expr, true);
            return null;
        }
        if ($this->isTranslationCall($node)) {
            $this->collectCall($node->getArgs());
        }
        return null;
    }

    /**
     * Store or forget the string value of a variable after it is assigned
     */
    private function trackAssignment(Expr $var, Expr $value, bool $isConcat): void
    {
        if (!$var instanceof Expr\Variable || !is_string($var->name)) {
            return;
        }
        $scopeIndex = array_key_last($this->variableScopes);
        $name = $var->name;
        $resolved = $this->resolveString($value);
        if ($isConcat) {
            $current = $this->variableScopes[$scopeIndex][$name] ?? null;
            $resolved = ($current === null || $resolved === null) ? null : $current . $resolved;
        }
        if ($resolved === null) {
            unset($this->variableScopes[$scopeIndex][$name]);
        } else {
            $this->variableScopes[$scopeIndex][$name] = $resolved;
        }
    }

    private function isTranslationCall(Node $node): bool
    {
        if ($node instanceof Expr\FuncCall) {
            $name = $node->name;
        } elseif ($node instanceof Expr\StaticCall) {
            if (!$node->class instanceof Node\Name || $node->class->toLowerString() !== strtolower(i18n::class)) {
                return false;
            }
            $name = $node->name;
        } else {
            return false;
        }
        if (!$name instanceof Node\Name && !$name instanceof Node\Identifier) {
            return false;
        }
        return $name->toLowerString() === '_t' && !$node->isFirstClassCallable();
    }

    /**
     * Get the key, default and comment from the arguments of a translation call.
     * The arguments follow the same rules as i18n::_t(): array arguments are injection values,
     * the first other argument is the default and the next string after it is the comment.
     *
     * @param Node\Arg[] $args
     */
    private function collectCall(array $args): void
    {
        if (empty($args) || $args[0]->unpack) {
            return;
        }
        $key = $this->resolveString($args[0]->value);
        if ($key === null) {
            return;
        }
        $default = null;
        $comment = null;
        $hasDefault = false;
        foreach (array_slice($args, 1) as $arg) {
            if ($arg->unpack || $arg->value instanceof Expr\Array_) {
                continue;
            }
            if (!$hasDefault) {
                $hasDefault = true;
                $default = $this->resolveString($arg->value);
                continue;
            }
            // Values that cannot be resolved can be injection arrays in variables
            $comment = $this->resolveString($arg->value);
            if ($comment !== null) {
                break;
            }
        }
        $this->calls[] = [
            'key' => $key,
            'default' => $default,
            'comment' => $comment,
        ];
    }

    /**
     * Get the string value of an expression, or null if it cannot be resolved without running the code
     */
    private function resolveString(Expr $expr): ?string
    {
        try {
            $value = $this->evaluator->evaluateSilently($expr);
        } catch (ConstExprEvaluationException $e) {
            return null;
        }
        return is_string($value) ? $value : null;
    }

    /**
     * Resolve the expressions that ConstExprEvaluator cannot resolve by itself
     */
    private function evaluateFallback(Expr $expr): mixed
    {
        if ($expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier
            && $expr->name->toLowerString() === 'class'
        ) {
            $class = $expr->class->toLowerString();
            if ($class === 'self') {
                return $this->getCurrentClassName();
            }
            if ($class === 'static' || $class === 'parent') {
                throw new ConstExprEvaluationException();
            }
            return $expr->class->toString();
        }
        if ($expr instanceof MagicConst\Class_) {
            // Outside of any class, __CLASS__ is an empty string
            return empty($this->classStack) ? '' : $this->getCurrentClassName();
        }
        if ($expr instanceof MagicConst\Trait_) {
            $class = end($this->classStack);
            return ($class && $class['isTrait']) ? $class['name'] : '';
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $scope = end($this->variableScopes);
            if (array_key_exists($expr->name, $scope)) {
                return $scope[$expr->name];
            }
        }
        throw new ConstExprEvaluationException();
    }

    /**
     * Get the name of the class that contains the current node.
     * Inside a trait or an anonymous class this is not known until runtime.
     */
    private function getCurrentClassName(): string
    {
        $class = end($this->classStack);
        if (!$class || $class['isTrait'] || $class['name'] === null) {
            throw new ConstExprEvaluationException();
        }
        return $class['name'];
    }
}
