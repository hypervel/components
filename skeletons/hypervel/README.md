<p align="center"><a href="https://hypervel.org" target="_blank"><img src="https://hypervel.org/logo.png" width="400" alt="Hypervel Logo"></a></p>

<p align="center">
<a href="https://github.com/hypervel/components/actions/workflows/skeletons.yml?query=branch%3Anext"><img src="https://github.com/hypervel/components/actions/workflows/skeletons.yml/badge.svg?branch=next" alt="Build Status"></a>
<a href="https://packagist.org/packages/hypervel/hypervel"><img src="https://img.shields.io/packagist/dt/hypervel/hypervel" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/hypervel/hypervel"><img src="https://img.shields.io/packagist/v/hypervel/hypervel" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/hypervel/hypervel"><img src="https://img.shields.io/packagist/l/hypervel/hypervel" alt="License"></a>
</p>

> [!IMPORTANT]
> This application skeleton is published as a read-only subtree split from **[hypervel/components](https://github.com/hypervel/components)**. All framework development, source code, issues, pull requests, and discussions live there — visit [hypervel/components](https://github.com/hypervel/components) for the full framework overview.

## Getting Started

> [!WARNING]
> The `next` framework isn't available on Packagist yet. Installing this skeleton's dependencies from Packagist gives you the legacy `0.4` framework. To try `next` from a checkout, follow the [skeleton workflow](https://github.com/hypervel/components/blob/next/.github/workflows/skeletons.yml) to install local packages.

If you're coming from Laravel, start with the [porting guide](https://github.com/hypervel/components/blob/next/src/docs/porting-from-laravel.md). Once you've installed the application dependencies, run `php artisan serve` to start the server.

Once the development server has started, the application will be available at [http://localhost:8000](http://localhost:8000).

For applications with a React frontend, see the official [React starter kit](https://github.com/hypervel/components/tree/next/skeletons/react-starter-kit).

## AI-Assisted Development

[Hypervel Boost](https://github.com/hypervel/boost) gives AI coding agents Hypervel-specific documentation, tools, and guidelines for the packages installed in your application. Install Boost as a development dependency, then run its installer:

```bash
composer require hypervel/boost --dev

php artisan boost:install
```

Boost can search version-specific documentation, inspect your application, query its database, read browser logs, generate tests, and execute code through Tinker. Its guidelines help coding agents follow Hypervel conventions.

## Resources

- [Documentation](https://github.com/hypervel/components/tree/next/src/docs)
- [Framework Repository & Issues](https://github.com/hypervel/components)
- [GitHub Discussions](https://github.com/hypervel/components/discussions)
- [Contribution Guide](https://github.com/hypervel/components/blob/next/src/docs/contributions.md)
- Security vulnerabilities: report privately by emailing Albert Chen at [albert@hypervel.org](mailto:albert@hypervel.org) instead of opening a public issue or discussion.

## License

The Hypervel framework is open-sourced software licensed under the [MIT license](LICENSE).
