<?php

use App\Mcp\Servers\DeerServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::local('deer', DeerServer::class);
