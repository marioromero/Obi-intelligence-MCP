<?php

namespace App\Mcp\Tools;

use App\Business\BusinessService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class BusinessTool extends Tool
{
    public function shouldRegister(): bool
    {
        return BusinessService::enabled();
    }

    public function toArray(): array
    {
        $definition = parent::toArray();
        $definition['inputSchema']['additionalProperties'] = false;

        return $definition;
    }

    public function handle(Request $request, BusinessService $service): ResponseFactory
    {
        [$status,$data] = $service->run(request(), $this instanceof ExecuteQueryTool, $request->all());

        return $status === 200 ? Response::structured($data) :
            (new ResponseFactory(Response::error($data['error']['message'])))->withStructuredContent($data);
    }
}
