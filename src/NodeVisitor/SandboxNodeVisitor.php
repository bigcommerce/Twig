<?php

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Twig\NodeVisitor;

use Twig\Environment;
use Twig\Node\CheckSecurityCallNode;
use Twig\Node\CheckSecurityNode;
use Twig\Node\CheckToStringNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\Binary\ConcatBinary;
use Twig\Node\Expression\Binary\EqualBinary;
use Twig\Node\Expression\Binary\GreaterBinary;
use Twig\Node\Expression\Binary\GreaterEqualBinary;
use Twig\Node\Expression\Binary\InBinary;
use Twig\Node\Expression\Binary\LessBinary;
use Twig\Node\Expression\Binary\LessEqualBinary;
use Twig\Node\Expression\Binary\MatchesBinary;
use Twig\Node\Expression\Binary\NotEqualBinary;
use Twig\Node\Expression\Binary\NotInBinary;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\BlockReferenceExpression;
use Twig\Node\Expression\ConditionalExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\Expression\TestExpression;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\PrintNode;

/**
 * @final
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class SandboxNodeVisitor extends AbstractNodeVisitor
{
    protected $inAModule = false;
    protected $tags;
    protected $filters;
    protected $functions;

    protected function doEnterNode(Node $node, Environment $env)
    {
        if ($node instanceof ModuleNode) {
            $this->inAModule = true;
            $this->tags = [];
            $this->filters = [];
            $this->functions = [];
        } elseif ($this->inAModule) {
            // look for tags
            if ($node->getNodeTag() && !isset($this->tags[$node->getNodeTag()])) {
                $this->tags[$node->getNodeTag()] = $node;
            }

            // look for filters
            if ($node instanceof FilterExpression && !isset($this->filters[$node->getNode('filter')->getAttribute('value')])) {
                $this->filters[$node->getNode('filter')->getAttribute('value')] = $node;
            }

            // look for functions
            if ($node instanceof FunctionExpression && !isset($this->functions[$node->getAttribute('name')])) {
                $this->functions[$node->getAttribute('name')] = $node;
            }

            // the .. operator is equivalent to the range() function
            if ($node instanceof RangeBinary && !isset($this->functions['range'])) {
                $this->functions['range'] = $node;
            }
        }

        // Wrap the children that this node implicitly coerces to string at
        // runtime (PHP string casts, comparisons, range bounds, the "empty"
        // test, template names resolved through the loader, ...) so the
        // implicit __toString() goes through the sandbox policy regardless of
        // where this node's result is used (CVE-2026-47732). ModuleNode is
        // handled too, for the {% extends %} parent expression.
        if ($this->inAModule) {
            if ($node instanceof PrintNode) {
                $this->wrapNode($node, 'expr');
            } elseif ($node instanceof ConcatBinary
                || $node instanceof EqualBinary
                || $node instanceof NotEqualBinary
                || $node instanceof GreaterBinary
                || $node instanceof GreaterEqualBinary
                || $node instanceof LessBinary
                || $node instanceof LessEqualBinary
                || $node instanceof MatchesBinary
                || $node instanceof RangeBinary
                || $node instanceof InBinary
                || $node instanceof NotInBinary
            ) {
                $this->wrapNode($node, 'left');
                $this->wrapNode($node, 'right');
            } elseif ($node instanceof FilterExpression) {
                $this->wrapNode($node, 'node');
                $this->wrapArrayNode($node, 'arguments');
            } elseif ($node instanceof FunctionExpression) {
                $this->wrapArrayNode($node, 'arguments');
            } elseif ($node instanceof GetAttrExpression) {
                // a method-like access may coerce any of its arguments to string
                if ($node->hasNode('arguments')) {
                    $this->wrapArrayNode($node, 'arguments');
                }
            } elseif ($node instanceof TestExpression) {
                // the "empty" test casts its operand to string in twig_test_empty();
                // other built-in tests (same as, null, divisible by, ...) do not
                // coerce their operands to string
                if ('empty' === $node->getAttribute('name')) {
                    $this->wrapNode($node, 'node');
                } elseif ('constant' === $node->getAttribute('name') && $node->hasNode('arguments')) {
                    // the "constant" test passes its first argument to constant()
                    $this->wrapArrayNode($node, 'arguments');
                }
            } elseif ($node instanceof BlockReferenceExpression) {
                // the block name (and template) are coerced to string by the runtime
                $this->wrapNode($node, 'name');
                $this->wrapNode($node, 'template');
            } elseif ($node instanceof IncludeNode || $node instanceof ImportNode) {
                // the loader resolves the template-name expression by coercing it to a string
                $this->wrapNode($node, 'expr');
            } elseif ($node instanceof ModuleNode && $node->hasNode('parent')) {
                $this->wrapNode($node, 'parent');
            }
        }

        return $node;
    }

    protected function doLeaveNode(Node $node, Environment $env)
    {
        if ($node instanceof ModuleNode) {
            $this->inAModule = false;

            $node->setNode('constructor_end', new Node([new CheckSecurityCallNode(), $node->getNode('constructor_end')]));
            $node->setNode('class_end', new Node([new CheckSecurityNode($this->filters, $this->tags, $this->functions), $node->getNode('class_end')]));
        }

        return $node;
    }

    private function wrapNode(Node $node, $name)
    {
        if (!$node->hasNode($name)) {
            return;
        }

        $expr = $node->getNode($name);
        if ($expr instanceof NameExpression || $expr instanceof GetAttrExpression) {
            $node->setNode($name, new CheckToStringNode($expr));
        } elseif ($expr instanceof ArrayExpression) {
            foreach ($expr as $subName => $_) {
                $this->wrapNode($expr, $subName);
            }
        } elseif ($expr instanceof ConditionalExpression) {
            // a ternary passes one of its branches through as its own value
            $this->wrapNode($expr, 'expr2');
            $this->wrapNode($expr, 'expr3');
        } elseif ($expr instanceof FilterExpression || $expr instanceof FunctionExpression) {
            // the call's return value may itself be a Stringable
            $node->setNode($name, new CheckToStringNode($expr));
        }
    }

    private function wrapArrayNode(Node $node, $name)
    {
        $args = $node->getNode($name);
        foreach ($args as $name => $_) {
            $this->wrapNode($args, $name);
        }
    }

    public function getPriority()
    {
        return 0;
    }
}

class_alias('Twig\NodeVisitor\SandboxNodeVisitor', 'Twig_NodeVisitor_Sandbox');
