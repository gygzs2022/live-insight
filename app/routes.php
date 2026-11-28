<?php
/**
 * 路由表。处理器签名：function (array $params): void
 */
declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AlertController;
use App\Controllers\AiController;
use App\Controllers\ApiController;
use App\Controllers\AuthController;
use App\Controllers\CompareController;
use App\Controllers\DashboardController;
use App\Controllers\IngestController;
use App\Controllers\MetricsController;
use App\Controllers\ReportController;
use App\Controllers\SessionController;
use App\Controllers\SettingsController;
use App\Controllers\SourceController;
use App\Controllers\UserController;

/** @var \App\Core\Router $router */

// 认证（登出只接受 POST，避免 GET 触发状态变更）
$router->get('/login', [AuthController::class, 'loginForm']);
$router->post('/login', [AuthController::class, 'login']);
$router->post('/logout', [AuthController::class, 'logout']);

// 账号自助
$router->get('/account/password', [AccountController::class, 'passwordForm']);
$router->post('/account/password', [AccountController::class, 'changePassword']);

// 用户管理（管理员）
$router->get('/users', [UserController::class, 'index']);
$router->post('/users/create', [UserController::class, 'store']);
$router->post('/users/update', [UserController::class, 'update']);
$router->post('/users/reset', [UserController::class, 'resetPassword']);

// 总览
$router->get('/', [DashboardController::class, 'index']);
$router->get('/overview', [DashboardController::class, 'index']);

// 场次
$router->get('/sessions', [SessionController::class, 'index']);
$router->get('/sessions/{id}', [SessionController::class, 'show']);
$router->post('/sessions/{id}/analyze', [SessionController::class, 'analyze']);
$router->post('/sessions/{id}/delete', [SessionController::class, 'destroy']);
$router->post('/sessions/{id}/note', [SessionController::class, 'saveNote']);
$router->get('/sessions/{id}/ai', [AiController::class, 'page']);
$router->post('/sessions/{id}/ai/summary', [AiController::class, 'summary']);
$router->post('/sessions/{id}/ai/chat', [AiController::class, 'chat']);
$router->post('/sessions/{id}/ai/anomalies', [AiController::class, 'anomalies']);

// 多场对比
$router->get('/compare', [CompareController::class, 'index']);
$router->get('/compare/export', [CompareController::class, 'exportCsv']);

// 指标字典
$router->get('/metrics', [MetricsController::class, 'index']);

// 数据接入
$router->get('/ingest', [IngestController::class, 'index']);
$router->post('/ingest/csv', [IngestController::class, 'uploadCsv']);
$router->post('/ingest/paste', [IngestController::class, 'paste']);
$router->post('/ingest/manual', [IngestController::class, 'manual']);
$router->post('/ingest/mock', [IngestController::class, 'mock']);
$router->post('/ingest/run', [IngestController::class, 'runSource']);
$router->post('/ingest/sync-all', [IngestController::class, 'syncAll']);
$router->get('/ingest/job/{id}', [IngestController::class, 'jobDetail']);
$router->get('/ingest/jobs', [IngestController::class, 'jobs']);

// 数据源
$router->get('/sources', [SourceController::class, 'index']);
$router->post('/sources/save', [SourceController::class, 'save']);
$router->post('/sources/test', [SourceController::class, 'test']);
$router->post('/sources/delete', [SourceController::class, 'destroy']);

// 告警
$router->get('/alerts', [AlertController::class, 'index']);
$router->post('/alerts/ack', [AlertController::class, 'ack']);
$router->post('/alerts/ack-bulk', [AlertController::class, 'ackBulk']);
$router->post('/alerts/rule/save', [AlertController::class, 'saveRule']);
$router->post('/alerts/rule/delete', [AlertController::class, 'deleteRule']);
$router->post('/alerts/rule/test', [AlertController::class, 'testRule']);

// 报告与导出
$router->get('/reports', [ReportController::class, 'index']);
$router->get('/reports/export/{id}', [ReportController::class, 'exportCsv']);
$router->post('/reports/generate', [ReportController::class, 'generate']);
$router->post('/reports/generate-period', [ReportController::class, 'generatePeriod']);
$router->get('/reports/download/{id}', [ReportController::class, 'download']);

// 设置
$router->get('/settings', [SettingsController::class, 'index']);
$router->post('/settings/ai', [SettingsController::class, 'saveAi']);
$router->post('/settings/ai/test', [SettingsController::class, 'testAi']);
$router->post('/settings/token/create', [SettingsController::class, 'createToken']);
$router->post('/settings/token/toggle', [SettingsController::class, 'toggleToken']);
$router->post('/settings/general', [SettingsController::class, 'saveGeneral']);
$router->get('/settings/logs/download', [SettingsController::class, 'downloadLogs']);
$router->get('/ingest/template', [IngestController::class, 'template']);

// 对外 REST API（Token 鉴权，供 AI/BI/第三方读取）
$router->get('/api/v1/health', [ApiController::class, 'health']);
$router->get('/api/v1/sessions', [ApiController::class, 'sessions']);
$router->get('/api/v1/sessions/{id}', [ApiController::class, 'session']);
$router->get('/api/v1/sessions/{id}/metrics', [ApiController::class, 'metrics']);
$router->get('/api/v1/sessions/{id}/context', [ApiController::class, 'context']);
$router->get('/api/v1/sessions/{id}/analysis', [ApiController::class, 'analysis']);
$router->post('/api/v1/sessions/{id}/summary', [ApiController::class, 'summary']);
$router->post('/api/v1/sessions/{id}/chat', [ApiController::class, 'chat']);
$router->post('/api/v1/ingest', [ApiController::class, 'ingest']);
$router->post('/api/v1/alerts/{id}/ack', [ApiController::class, 'ackAlert']);
