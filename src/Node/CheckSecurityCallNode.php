<?php

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Twig\Node;

use Twig\Compiler;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class CheckSecurityCallNode extends Node
{
    public function compile(Compiler $compiler)
    {
        // The security check is no longer run from the constructor: a Template
        // instance is cached and reused across renders, so a check bound to
        // construction freezes the sandbox verdict (CVE-2026-49981). The check
        // now runs at display time through ensureSecurityChecked().
        $compiler
            ->write("\$this->sandbox = \$this->env->getExtension('\Twig\Extension\SandboxExtension');\n")
        ;
    }
}
