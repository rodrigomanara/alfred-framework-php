# Custom/ — your overrides of App/

Put changes to the shipped application, including the framework core in
`App/Core/`, here instead of editing `App/`, so `App/` can be updated without
merge conflicts. Namespace: `Albert\Custom\…` (already
autoloaded, no `composer dump-autoload` needed). Mirror the path in `App/`:

| To override… | Create | How it wins |
|---|---|---|
| A class (controller, middleware, command, policy, `User` model) | `Custom/<same path>.php`, class `Albert\Custom\<same>` **extending** the App class | The container builds it wherever the App class is requested |
| A Twig template | `Custom/resources/views/<same path>.twig` | Found first; extend the original with `{% extends '@app/<path>.twig' %}` |
| A static page | `Custom/resources/views/pages/<same path>.twig` | Replaces the App page in `static:build` |
| Routes | `Custom/routes/web.php`, `Custom/routes/api.php` (same closure format) | Loaded **before** App's; first matching route wins. App routes stay registered |
| A migration | `Custom/migrations/<same file name>.php` | Replaces the App file of that name; new names run in date order with App's |
| The GraphQL schema | `Custom/graphql/schema.php` | Used instead of `App/graphql/schema.php` |
| A console command | `Custom/Commands/<Name>.php` | Same command name replaces App's (repeat `#[AsCommand]`: attributes aren't inherited) |

Example — change how the task list is rendered:

```php
<?php
// Custom/Http/Controllers/TaskController.php
namespace Albert\Custom\Http\Controllers;

use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;

class TaskController extends \Albert\App\Http\Controllers\TaskController
{
    public function index(Request $request): Response
    {
        $response = parent::index($request);
        $response->headers->set('X-Tasks-Version', '2');

        return $response;
    }
}
```

Core classes work the same way: `Custom/Core/Session/Middleware/StartSession.php`
(class `Albert\Custom\Core\Session\Middleware\StartSession` extending the App/Core one)
replaces it on every route that lists it by class name. Objects the bootstrap creates
directly with `new` (global middleware, View, Migrator, auth services) aren't swapped:
change those in `bootstrap-low-level.php`.

Limit: static calls written in code (`Task::find()`, `User::create()`) always use
the class they name. Overriding a model therefore only affects code that asks the
framework for it (the auth user model, policies); to change model behaviour
elsewhere, also override the controllers that use it.

New features still belong in `App/` (the `make:*` generators write there); this
folder is only for replacing or extending what `App/` ships.
