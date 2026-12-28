# Frontend

- [Introduction](#introduction)
- [Using PHP](#using-php)
    - [PHP and Blade](#php-and-blade)
- [Using React, Svelte, or Vue](#using-react-svelte-or-vue)
- [Bundling Assets](#bundling-assets)

<a name="introduction"></a>
## Introduction

Hypervel is a backend framework that provides all of the features you need to build modern web applications, such as [routing](/docs/{{version}}/routing), [validation](/docs/{{version}}/validation), [caching](/docs/{{version}}/cache), [queues](/docs/{{version}}/queues), [file storage](/docs/{{version}}/filesystem), and more. However, we believe it's important to offer developers a beautiful full-stack experience, including powerful approaches for building your application's frontend.

There are two primary ways to tackle frontend development when building an application with Hypervel, and which approach you choose is determined by whether you would like to build your frontend by leveraging PHP or by using JavaScript frameworks such as React, Svelte, and Vue. We'll discuss both of these options below so that you can make an informed decision regarding the best approach to frontend development for your application.

<a name="using-php"></a>
## Using PHP

<a name="php-and-blade"></a>
### PHP and Blade

In the past, most PHP applications rendered HTML to the browser using simple HTML templates interspersed with PHP `echo` statements which render data that was retrieved from a database during the request:

```blade
<div>
    <?php foreach ($users as $user): ?>
        Hello, <?php echo $user->name; ?> <br />
    <?php endforeach; ?>
</div>
```

In Hypervel, this approach to rendering HTML can still be achieved using [views](/docs/{{version}}/views) and [Blade](/docs/{{version}}/blade). Blade is an extremely light-weight templating language that provides convenient, short syntax for displaying data, iterating over data, and more:

```blade
<div>
    @foreach ($users as $user)
        Hello, {{ $user->name }} <br />
    @endforeach
</div>
```

When building applications in this fashion, form submissions and other page interactions typically receive an entirely new HTML document from the server and the entire page is re-rendered by the browser. Even today, many applications may be perfectly suited to having their frontends constructed in this way using simple Blade templates.

<a name="growing-expectations"></a>
#### Growing Expectations

However, as user expectations regarding web applications have matured, many developers have found the need to build more dynamic frontends with interactions that feel more polished. In light of this, some developers choose to begin building their application's frontend using JavaScript frameworks such as React, Svelte, and Vue.

Others, preferring to keep server-rendered HTML at the center of their application, may use Blade alongside small JavaScript libraries such as [Alpine.js](https://alpinejs.dev/) to add interactivity only where it is needed.

<a name="using-react-svelte-or-vue"></a>
## Using React, Svelte, or Vue

You can mount a [React](/docs/{{version}}/vite#react), [Svelte](/docs/{{version}}/vite#svelte), or [Vue](/docs/{{version}}/vite#vue) component in a Blade view. This lets you add interactive features to individual pages while Hypervel handles routing and renders the rest of the HTML.

For a single-page application, you may prefer to handle navigation in JavaScript and have your Hypervel routes return [JSON responses](/docs/{{version}}/responses#json-responses). If your frontend and API share the same top-level domain, you can use [Sanctum](/docs/{{version}}/sanctum#spa-authentication) to authenticate requests using session cookies.

<a name="bundling-assets"></a>
## Bundling Assets

Hypervel uses [Vite](https://vitejs.dev) to bundle your application's CSS and JavaScript for production and to reload changes during development. The application's `vite.config.js` file registers the `laravel-vite-plugin` package and defines the entry points for your assets.

> [!NOTE]
> For more detailed documentation on utilizing Vite with Hypervel, please see our [dedicated documentation on bundling and compiling your assets](/docs/{{version}}/vite).
