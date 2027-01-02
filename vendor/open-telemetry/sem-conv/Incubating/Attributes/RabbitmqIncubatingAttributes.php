<?php

// DO NOT EDIT, this is an Auto-generated file from script/semantic-conventions

declare(strict_types=1);

namespace OpenTelemetry\SemConv\Incubating\Attributes;

/**
 * Semantic attributes and corresponding values for rabbitmq.
 * @see https://opentelemetry.io/docs/specs/semconv/registry/attributes/rabbitmq/
 * May contain @experimental Semantic Conventions which may change or be removed in the future.
 */
interface RabbitmqIncubatingAttributes
{
    /**
     * The RabbitMQ cluster name, obtained from the broker metadata exposed through the RabbitMQ client API.
     *
     * RabbitMQ derives the default [cluster name](https://www.rabbitmq.com/docs/configure#cluster-name) from the first node in the cluster.
     *
     * @experimental
     */
    public const RABBITMQ_CLUSTER_NAME = 'rabbitmq.cluster.name';

    /**
     * RabbitMQ message routing key.
     *
     * @experimental
     */
    public const RABBITMQ_DESTINATION_ROUTING_KEY = 'rabbitmq.destination.routing_key';

    /**
     * RabbitMQ message delivery tag
     *
     * @experimental
     */
    public const RABBITMQ_MESSAGE_DELIVERY_TAG = 'rabbitmq.message.delivery_tag';

    /**
     * The name of the RabbitMQ virtual host that the messaging operation is scoped to.
     *
     * RabbitMQ [virtual hosts](https://www.rabbitmq.com/docs/vhosts) provide logical grouping and separation of resources (exchanges, queues, bindings) within a single broker or cluster.
     *
     * @experimental
     */
    public const RABBITMQ_VHOST_NAME = 'rabbitmq.vhost.name';

}
