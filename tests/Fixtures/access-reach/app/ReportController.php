<?php

namespace ReachFixture;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

class ReportController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless($request->user()?->can('reports.view'), 403);

            return $next($request);
        })->except('ping');

        $this->middleware(function ($request, $next) {
            $this->ensureExporter();

            return $next($request);
        })->only('export');

        // Runs before the route's middleware: no user yet, so it protects nothing.
        abort_unless(Gate::allows('reports.early'), 403);
    }

    public function index(): string
    {
        return 'reports';
    }

    public function export(): string
    {
        return 'export';
    }

    public function ping(): string
    {
        return 'pong';
    }

    private function ensureExporter(): void
    {
        abort_unless(Gate::allows('reports.export'), 403);
    }
}
