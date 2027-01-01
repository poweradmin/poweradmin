<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Logs;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

/**
 * Changes are visible to the processors registered after the one that makes them.
 *
 * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.61.0/specification/logs/sdk.md#readwritelogrecord
 */
class ReadWriteLogRecord extends ReadableLogRecord
{
    /**
     * Sets the trace id, span id and trace flags from the span in the context.
     */
    #[\Override]
    public function setContext(?ContextInterface $context = null): self
    {
        parent::setContext($context);
        $this->spanContext = Span::fromContext($context ?? Context::getCurrent())->getContext();

        return $this;
    }

    /**
     * The value is subject to the attribute limits. A null value removes the attribute.
     */
    #[\Override]
    public function setAttribute(string $name, mixed $value): self
    {
        $this->attributesBuilder[$name] = $value;
        $this->convertedAttributes = null;

        return $this;
    }

    public function removeAttribute(string $name): self
    {
        unset($this->attributesBuilder[$name]);
        $this->convertedAttributes = null;

        return $this;
    }
}
