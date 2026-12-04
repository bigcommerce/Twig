<?php

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Twig\Extension;

use Twig\NodeVisitor\SandboxNodeVisitor;
use Twig\Sandbox\SecurityPolicyInterface;
use Twig\TokenParser\SandboxTokenParser;

/**
 * @final
 */
class SandboxExtension extends AbstractExtension
{
    protected $sandboxedGlobally;
    protected $sandboxed;
    protected $policy;

    public function __construct(SecurityPolicyInterface $policy, $sandboxed = false)
    {
        $this->policy = $policy;
        $this->sandboxedGlobally = $sandboxed;
    }

    public function getTokenParsers()
    {
        return [new SandboxTokenParser()];
    }

    public function getNodeVisitors()
    {
        return [new SandboxNodeVisitor()];
    }

    public function enableSandbox()
    {
        $this->sandboxed = true;
    }

    public function disableSandbox()
    {
        $this->sandboxed = false;
    }

    public function isSandboxed()
    {
        return $this->sandboxedGlobally || $this->sandboxed;
    }

    public function isSandboxedGlobally()
    {
        return $this->sandboxedGlobally;
    }

    public function setSecurityPolicy(SecurityPolicyInterface $policy)
    {
        $this->policy = $policy;
    }

    public function getSecurityPolicy()
    {
        return $this->policy;
    }

    public function checkSecurity($tags, $filters, $functions)
    {
        if ($this->isSandboxed()) {
            $this->policy->checkSecurity($tags, $filters, $functions);
        }
    }

    public function checkMethodAllowed($obj, $method)
    {
        if ($this->isSandboxed()) {
            $this->policy->checkMethodAllowed($obj, $method);
        }
    }

    public function checkPropertyAllowed($obj, $method)
    {
        if ($this->isSandboxed()) {
            $this->policy->checkPropertyAllowed($obj, $method);
        }
    }

    public function ensureToStringAllowed($obj)
    {
        if (!$this->isSandboxed()) {
            return $obj;
        }

        return $this->doEnsureToStringAllowed($obj, new \SplObjectStorage());
    }

    private function doEnsureToStringAllowed($obj, \SplObjectStorage $seen)
    {
        if (\is_array($obj)) {
            foreach ($obj as $v) {
                if ($v) {
                    $this->doEnsureToStringAllowed($v, $seen);
                }
            }

            return $obj;
        }

        if (\is_object($obj) && method_exists($obj, '__toString')) {
            $this->policy->checkMethodAllowed($obj, '__toString');
        }

        // A Traversable would later be materialised (e.g. by filters such as
        // "join" or "replace", or by the "in"/"not in" operators) and its
        // elements coerced to string by PHP itself, bypassing the policy.
        // Materialise it now and recursively check the contents (CVE-2026-48807).
        if ($obj instanceof \Traversable) {
            // guard against a self-referencing iterable to avoid infinite recursion
            if (isset($seen[$obj])) {
                return $obj;
            }

            $seen[$obj] = true;
            $array = iterator_to_array($obj);
            $this->doEnsureToStringAllowed($array, $seen);

            // return the materialised array for a non-Stringable Traversable so
            // that a one-shot iterator (e.g. a Generator) is not exhausted for
            // the consumer; a Stringable container is returned as-is so "{{ obj }}"
            // keeps using its __toString()
            if (!(\is_object($obj) && method_exists($obj, '__toString'))) {
                return $array;
            }
        }

        return $obj;
    }

    public function getName()
    {
        return 'sandbox';
    }
}

class_alias('Twig\Extension\SandboxExtension', 'Twig_Extension_Sandbox');
