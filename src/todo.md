## Todo List

### Phase 1: Research Laravel and competitive analysis
- [x] Research Laravel's core features, architecture, and ecosystem.
- [x] Identify key competitors and their strengths/weaknesses.
- [x] Analyze market trends and user needs for web frameworks.
- [x] Summarize findings in a research report.

### Phase 2: Design framework architecture and core features
- [x] Define the overall architecture of the new framework.
- [x] Outline core features and modules.
- [x] Specify design principles and conventions.

### Phase 3: Implement core framework components
- [x] Set up project structure and basic dependencies.
- [x] Implement core utilities and helper functions.
- [x] Develop a dependency injection container.

### Phase 4: Create routing and middleware system
- [x] Design and implement a flexible routing system. (`Albert\Http\Router`/`Route` — method-based routes, `{param}` segments, named routes.)
- [x] Develop a middleware pipeline for request processing. (`Albert\Http\MiddlewareInterface` + onion-style pipeline in `Kernel`.)

### Phase 5: Implement ORM and database layer
- [x] Create a database abstraction layer. (`Albert\Database\Connection` — Doctrine DBAL-backed, sqlite by default, MySQL/Postgres via env config.)
- [x] Design and implement a full Object-Relational Mapper (ORM). (`Albert\App\Core\Database\Model` + `QueryBuilder`: fluent where/orWhere/whereIn/orderBy/limit/paginate/bulk update+delete; `hasOne`/`hasMany`/`belongsTo`/`belongsToMany` with lazy + eager (`with('a.b')`) loading and attach/detach/sync; casts; timestamps; dirty tracking; `findOrFail` → 404. Migrations: `Migrations\Migration`/`Schema`/`Blueprint`/`Migrator`, files in `App/migrations/`. Not yet: polymorphic/has-many-through relations, scopes, soft deletes.)

### Phase 6: Build templating engine and view system
- [x] Develop a templating engine. (Twig, via `Albert\View\View`.)
- [x] Implement a view rendering system. (`View::render()`; example template at `resources/views/welcome.twig`.)

### Phase 7: Create CLI tools and project scaffolding
- [x] Build command-line interface (CLI) tools for common tasks. (`bin/console` on Symfony Console: `route:list`, `make:controller`.)
- [x] Develop broader project scaffolding for quick setup. (`setup`, `migrate`/`migrate:rollback`/`migrate:status`, `make:model [-m]`, `make:migration`, `make:middleware`, `make:crud`; generators in `App/Core/Console/Scaffold/`.)
- [x] add support for RestApi (`Router::group()`/`resource()`, `ApiMiddleware`, `JsonResponse`, `Validator`, `HttpException`, 405/`Allow`, `Model::paginate()`, `make:controller --api`, example `/api/posts`).
- [x] add support for GraphQL (`webonyx/graphql-php`; `App/Core/GraphQL/GraphQLServer` + `GraphQLController` at `POST /api/graphql`, schema in `App/graphql/schema.php`; depth/complexity limits, introspection only with APP_DEBUG, masked errors. Not yet: DataLoader batching for N+1 in nested resolvers.)
- [x] add support a custom folder so new development will be done there not on the main files (top-level `src/App/` directory, namespace `App\`, holds controllers/models/routes/views; `src/` is now framework-core only.)
- [x] add feature to generate a model setup (Controller , View and Module) (`make:crud Name --fields="title:string,body:text?"`: model + migration + API controller + web controller + index/show Twig views + routes. HTML views are read-only until phase 8 adds sessions/CSRF; writes go through the JSON API.)
- [x] Override App without editing it: `src/Custom/` (namespace `Albert\Custom\`) mirrors App/ — class subclasses via the container (`AppOverrides` + `Container::setClassResolver()`), Twig templates (`@app/…` to extend the original), route files (loaded first), migrations, GraphQL schema, static pages, console commands. See `src/Custom/README.md`.
### Phase 8: Develop authentication and security features
- [x] Implement authentication and authorization mechanisms. (`App/Core/Session/`: server-side sessions (`sessions` table, rows keyed by SHA-256 of the id), flash data, `StartSession` + `VerifyCsrfToken` middleware ("web" group in `App/routes/web.php`). `App/Core/Auth/`: `AuthManager` (session login: `attempt/login/logout/user`; bearer tokens via `AuthenticateWithToken`), `AccessToken` + `TokenRepository` (hashed personal access tokens with abilities + expiry, `TokenAbility` middleware), `Gate` (abilities, policies, `before()`, `Authorize` middleware), `Authenticate`/`RedirectIfAuthenticated` middleware, Twig helpers (`csrf_field`, `auth_user`, `can`, `old`, `errors`, `flash`). Kernel: parameterised middleware `Class:arg1,arg2`. CLI: `user:create`, `token:create`. Not yet: password reset / email verification (needs mail), remember-me, 2FA, OAuth.)
- [x] Integrate security best practices. (HttpOnly + SameSite=Lax session cookie, `__Host-`/Secure on HTTPS; id rotation on login/logout; strict session ids; CSRF token (constant-time) + Origin/Sec-Fetch-Site check; bcrypt/Argon2id with rehash on login, 72-byte limit; timing-equalised login (no user enumeration); `LoginThrottle` per account+IP and per IP; open-redirect-safe `RedirectResponse::safePath()/back()`; hidden password hashes; non-fillable `is_admin`/`user_id`; 404 (not 403) for other users' records; tokens only via `Authorization` header; HttpFoundation `BadRequestException` → 400 instead of 500. Tests: `tests/Security/AuthSecurityTest.php`.)

### Phase 9: Build example applications and demos
- [x] Develop a variety of example applications. (Task app: HTML forms with CSRF at `/tasks` (+ `/login`, `/register`, `/account/tokens`), JSON API with bearer tokens + abilities at `/api/tasks` and `/api/auth/token`, ownership via `App/Policies/TaskPolicy`; the existing Post blog API (REST + GraphQL). `bin/console demo:seed` (APP_DEBUG only) creates `demo@example.com` / `password123`.)
- [x] Create interactive demos showcasing framework features. (`/demo`: live routing/escaping, REST, validation (422), GraphQL, token issuance + ability scoping, CSRF rejection, and the route table, driven by `public/assets/demo.js`.)

### Phase 10: Create comprehensive documentation
- [ ] Write detailed documentation for all framework components.
- [ ] Provide tutorials and guides for common use cases.

### Phase 11: Package and deploy framework for distribution
- [ ] Prepare the framework for distribution.
- [ ] Set up deployment pipelines.

### Phase 12: Present final framework to user
- [ ] Present the completed framework to the user.
- [ ] Provide access to code, documentation, and demos.

