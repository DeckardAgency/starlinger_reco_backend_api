<?php

namespace App\Exception;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * An HTTP error whose answer carries data the caller acts on, not just a sentence:
 * the webshop needs to know WHICH products are gone or WHAT the cart costs now.
 * StructuredProblemSubscriber renders it as an RFC 7807 problem document (`detail`
 * = the exception message, as for every other API error) with these extension
 * members added.
 */
interface StructuredProblemInterface extends HttpExceptionInterface
{
    /** @return array<string, mixed> extension members, merged into the problem document */
    public function getProblemExtensions(): array;
}
