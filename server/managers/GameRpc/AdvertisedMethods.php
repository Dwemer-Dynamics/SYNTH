<?php

// AdvertisedMethods: the game calls one connected client really answers, read once from its `session.info` (`methods`). A
// method is on GameRpcMethods::METHODS when the protocol allows it; it is advertised only when this client registered it. Every
// caller asks here first, so the server never calls a method an older or narrower client lacks.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

/** The method list of one client, from session.info, kept for the life of this object. */
final class AdvertisedMethods
{
    /** @var list<string>|null */
    private ?array $methods = null;

    public function __construct(private readonly GameRpcClient $client, private readonly int $timeoutMs = 500)
    {
    }

    /**
     * The advertised methods. A client that answers session.info without `methods` predates the list and answers ping and
     * session.info only; one that cannot be asked advertises nothing.
     *
     * @return list<string>
     */
    public function methods(): array
    {
        if ($this->methods !== null) {
            return $this->methods;
        }
        try {
            $info = $this->client->call(GameRpcMethods::SESSION_INFO, [], $this->timeoutMs);
        } catch (GameRpcException) {
            return $this->methods = [];
        }
        $listed = $info['methods'] ?? [GameRpcMethods::PING, GameRpcMethods::SESSION_INFO];
        $methods = [];
        foreach (is_array($listed) ? $listed : [] as $method) {
            if (is_string($method) && GameRpcMethods::isAllowed($method)) {
                $methods[] = $method;
            }
        }

        return $this->methods = array_values(array_unique($methods));
    }

    public function supports(string $method): bool
    {
        return in_array($method, $this->methods(), true);
    }
}
