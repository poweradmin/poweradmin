<?php

// DO NOT EDIT, this is an Auto-generated file from script/semantic-conventions

declare(strict_types=1);

namespace OpenTelemetry\SemConv\Attributes;

/**
 * Semantic attributes and corresponding values for network.
 * @see https://opentelemetry.io/docs/specs/semconv/registry/attributes/network/
 */
interface NetworkAttributes
{
    /**
     * Local address of the network connection - IP address or UNIX domain socket name.
     *
     * @stable
     */
    public const NETWORK_LOCAL_ADDRESS = 'network.local.address';

    /**
     * Local port number of the network connection.
     *
     * @stable
     */
    public const NETWORK_LOCAL_PORT = 'network.local.port';

    /**
     * Peer address of the network connection - IP address or UNIX domain socket name.
     *
     * @stable
     */
    public const NETWORK_PEER_ADDRESS = 'network.peer.address';

    /**
     * Peer port number of the network connection.
     *
     * @stable
     */
    public const NETWORK_PEER_PORT = 'network.peer.port';

    /**
     * [OSI application layer](https://wikipedia.org/wiki/Application_layer) or non-OSI equivalent.
     * The value SHOULD be normalized to lowercase.
     * @stable
     */
    public const NETWORK_PROTOCOL_NAME = 'network.protocol.name';

    /**
     * The actual version of the protocol used for network communication.
     * If protocol version is subject to negotiation (for example using [ALPN](https://www.rfc-editor.org/rfc/rfc7301.html)), this attribute SHOULD be set to the negotiated version. If the actual protocol version is not known, this attribute SHOULD NOT be set.
     *
     * @stable
     */
    public const NETWORK_PROTOCOL_VERSION = 'network.protocol.version';

    /**
     * [OSI transport layer](https://wikipedia.org/wiki/Transport_layer), [IANA protocol number](https://www.iana.org/assignments/protocol-numbers) keyword for IP packets, or [inter-process communication method](https://wikipedia.org/wiki/Inter-process_communication).
     *
     * The value SHOULD be normalized to lowercase.
     *
     * For IP packets, well-known values are IANA protocol-number
     * keywords, lowercased
     * ([Assigned Internet Protocol Numbers](https://www.iana.org/assignments/protocol-numbers))
     * from the IPv4 `Protocol` or IPv6 `Next Header` field. `ipv4` and
     * `ipv6` mean IP-in-IP encapsulation, not `network.type`. `pipe`,
     * `unix`, and `quic` are not IANA protocol numbers.
     *
     * Consider always setting the transport when setting a port number, since
     * a port number is ambiguous without knowing the transport. For example
     * different processes could be listening on TCP port 12345 and UDP port 12345.
     *
     * If the instrumentation unwraps IP-in-IP, GRE, or ESP, it SHOULD set
     * `network.transport` to the inner protocol. Otherwise it MAY emit
     * `ipv4`, `ipv6`, `gre`, or `esp`.
     *
     * @stable
     */
    public const NETWORK_TRANSPORT = 'network.transport';

    /**
     * TCP (IANA protocol 6)
     * @stable
     */
    public const NETWORK_TRANSPORT_VALUE_TCP = 'tcp';

    /**
     * UDP (IANA protocol 17)
     * @stable
     */
    public const NETWORK_TRANSPORT_VALUE_UDP = 'udp';

    /**
     * Named or anonymous pipe. Not IANA protocol 131 (Private IP Encapsulation within IP).
     * @stable
     */
    public const NETWORK_TRANSPORT_VALUE_PIPE = 'pipe';

    /**
     * UNIX domain socket
     * @stable
     */
    public const NETWORK_TRANSPORT_VALUE_UNIX = 'unix';

    /**
     * QUIC transport protocol. Not an IANA protocol number; QUIC typically runs over UDP.
     * @stable
     */
    public const NETWORK_TRANSPORT_VALUE_QUIC = 'quic';

    /**
     * [EtherType](https://wikipedia.org/wiki/EtherType) of the observed frame, or [OSI network layer](https://wikipedia.org/wiki/Network_layer) / non-OSI equivalent for non-Ethernet networks.
     *
     * The value SHOULD be normalized to lowercase.
     *
     * Well-known values are IEEE 802 EtherTypes. See
     * [IANA IEEE 802 Numbers](https://www.iana.org/assignments/ieee-802-numbers#ieee-802-numbers-1).
     * An EtherType may name an L2 encapsulation (`vlan`) or an L3 payload
     * (`ipv4`).
     *
     * If the instrumentation unwraps L2 encapsulations (`vlan`, `qinq`,
     * `macsec`, `pbb`), it SHOULD set `network.type` to the inner EtherType.
     * Otherwise it MAY emit the encapsulation type.
     *
     * `ipv4` and `ipv6` here are EtherTypes, not IANA protocol numbers.
     *
     * @stable
     */
    public const NETWORK_TYPE = 'network.type';

    /**
     * IPv4 (EtherType 0x0800)
     * @stable
     */
    public const NETWORK_TYPE_VALUE_IPV4 = 'ipv4';

    /**
     * IPv6 (EtherType 0x86DD)
     * @stable
     */
    public const NETWORK_TYPE_VALUE_IPV6 = 'ipv6';

}
