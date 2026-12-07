<?php

namespace SebLucas\Cops\Framework;

/**
 * Interface for classes that have a context
 * @see \SebLucas\Cops\Framework\HasContextTrait
 */
interface HasContextInterface
{
    /**
     * Summary of setContext
     * @param RequestContext $context
     * @return void
     */
    public function setContext($context);

    /**
     * Summary of getContext
     * @return RequestContext
     */
    public function getContext();
}
