<?php

namespace SilverStripe\Core\Manifest;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

class ClassManifestVisitor extends NodeVisitorAbstract
{

    private $classes = [];

    private $traits = [];

    private $interfaces = [];

    private bool $includeEnums;

    private $enums = [];

    private bool $mayReturnEarly = false;

    public function __construct()
    {
        $this->includeEnums = version_compare(phpversion(), '8.1.0', '>');
    }

    public function resetState()
    {
        $this->classes = [];
        $this->traits = [];
        $this->enums = [];
        $this->interfaces = [];
        $this->mayReturnEarly = false;
    }

    public function beforeTraverse(array $nodes)
    {
        $this->resetState();
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Node\Stmt\Class_) {
            $extends = [];
            $interfaces = [];

            if ($node->extends) {
                $extends = [(string)$node->extends];
            }

            if ($node->implements) {
                foreach ($node->implements as $interface) {
                    $interfaces[] = (string)$interface;
                }
            }

            $this->classes[(string)$node->namespacedName] = [
                'extends' => $extends,
                'interfaces' => $interfaces,
            ];
        } elseif ($node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\Return_) {
            // Any `if` counts, as ClassContentRemover can strip the `return` out of its body
            $this->mayReturnEarly = true;
        } elseif ($node instanceof Node\Stmt\Trait_) {
            $this->traits[(string)$node->namespacedName] = [];
        } elseif ($this->includeEnums && $node instanceof Node\Stmt\Enum_) {
            $interfaces = [];
            foreach ($node->implements as $interface) {
                $interfaces[] = (string)$interface;
            }
            $this->enums[(string)$node->namespacedName] = [
                'interfaces' => $interfaces,
            ];
        } elseif ($node instanceof Node\Stmt\Interface_) {
            $extends = [];
            foreach ($node->extends as $ancestor) {
                $extends[] = (string)$ancestor;
            }
            $this->interfaces[(string)$node->namespacedName] = [
                'extends' => $extends,
            ];
        }
        if (!$node instanceof Node\Stmt\Namespace_) {
            //break out of traversal as we only need highlevel information here!
            return NodeTraverser::DONT_TRAVERSE_CHILDREN;
        }
    }

    public function getClasses()
    {
        return $this->classes;
    }

    public function getTraits()
    {
        return $this->traits;
    }

    public function getEnums()
    {
        return $this->enums;
    }

    public function getInterfaces()
    {
        return $this->interfaces;
    }

    public function mayReturnEarly(): bool
    {
        return $this->mayReturnEarly;
    }
}
