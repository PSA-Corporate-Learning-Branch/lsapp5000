<?php

/**
 * API Index — Endpoint Discovery
 *
 * Returns a JSON listing of all available API endpoints with their
 * supported methods, descriptions, and authentication requirements.
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET');
apiRequireAuth();

apiSuccess([
    'name' => 'LSApp API',
    'version' => '1.0',
    'authentication' => [
        'methods' => [
            'bearer_token' => 'Send an Authorization: Bearer <token> header. Tokens are managed via /api/tokens.php.',
            'browser_session' => 'Authenticate via REMOTE_USER (IDIR). State-changing methods require an X-CSRF-Token header.',
        ],
        'rate_limiting' => 'Token-based requests are limited to 60 requests per minute by default (configurable per token).',
    ],
    'endpoints' => [
        [
            'path' => '/api/index.php',
            'methods' => ['GET'],
            'description' => 'This endpoint — lists all available API endpoints.',
        ],
        [
            'path' => '/api/tokens.php',
            'methods' => ['GET', 'POST', 'DELETE'],
            'description' => 'Manage API tokens. Superadmins see all tokens; users see their own.',
        ],
        [
            'path' => '/api/courses.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Course CRUD with FTS5 search, taxonomy filters, and pagination.',
        ],
        [
            'path' => '/api/classes.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Class scheduling CRUD with course, venue, date, and status filters.',
        ],
        [
            'path' => '/api/people.php',
            'methods' => ['GET', 'PUT', 'PATCH'],
            'description' => 'People directory. GET list/detail, PUT self-edit or superadmin update.',
        ],
        [
            'path' => '/api/venues.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH'],
            'description' => 'Training venue management with city and status filters.',
        ],
        [
            'path' => '/api/teams.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Team CRUD with member counts and hierarchy.',
        ],
        [
            'path' => '/api/topics.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Topics taxonomy CRUD with course counts.',
        ],
        [
            'path' => '/api/audiences.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Audiences taxonomy CRUD with course counts.',
        ],
        [
            'path' => '/api/delivery-methods.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Delivery methods taxonomy CRUD with course counts.',
        ],
        [
            'path' => '/api/partners.php',
            'methods' => ['GET', 'PUT', 'PATCH'],
            'description' => 'Learning partners with contacts and course counts.',
        ],
        [
            'path' => '/api/development-partners.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Development partner CRUD with linked courses.',
        ],
        [
            'path' => '/api/course-changes.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH'],
            'description' => 'Course change requests with comments, timeline, files, and links sub-resources.',
        ],
        [
            'path' => '/api/resource-reviews.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Resource reviews — owner-scoped for non-superadmins.',
        ],
        [
            'path' => '/api/saved-queries.php',
            'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Saved SQL queries with parameterised execution (superadmin only).',
        ],
        [
            'path' => '/api/email-templates.php',
            'methods' => ['GET', 'PUT', 'PATCH'],
            'description' => 'Email templates (superadmin only). Lookup by id or slug.',
        ],
        [
            'path' => '/api/access-requests.php',
            'methods' => ['GET', 'PUT', 'PATCH'],
            'description' => 'Onboarding access requests — list and approve/deny.',
        ],
        [
            'path' => '/api/audit-log.php',
            'methods' => ['GET'],
            'description' => 'Read-only audit log with entity, actor, and date filters.',
        ],
        [
            'path' => '/api/settings.php',
            'methods' => ['GET', 'PUT', 'PATCH', 'DELETE'],
            'description' => 'Application settings (superadmin only). Encrypted values are masked in GET.',
        ],
        [
            'path' => '/api/sync.php',
            'methods' => ['GET'],
            'description' => 'Sync run history and status (superadmin only).',
        ],
        [
            'path' => '/api/newsletters.php',
            'methods' => ['GET'],
            'description' => 'Newsletter list and subscriber details (superadmin only). Separate database.',
        ],
        [
            'path' => '/api/search.php',
            'methods' => ['GET'],
            'description' => 'Cross-entity search across courses (FTS5), people, and classes.',
        ],
    ],
]);
