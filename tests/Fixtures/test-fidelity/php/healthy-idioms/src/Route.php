<?php

namespace App;

enum Leg: string
{
    case Air = 'air';
    case Sea = 'sea';

    const Home = self::Air;
}

enum Suit
{
    case Hearts;
    case Spades;
}

interface Router
{
    public const LIMIT = 3;

    public function last(): Leg;

    public function reroute(Leg $to): bool;

    public function deal(Suit $suit): bool;
}

final class Dispatch
{
    public function __construct(private Router $router) {}

    public function send(Leg $to): bool
    {
        return $this->router->reroute($to);
    }

    public function last(): Leg
    {
        return $this->router->last();
    }

    public function play(Suit $suit): bool
    {
        return $this->router->deal($suit);
    }
}
