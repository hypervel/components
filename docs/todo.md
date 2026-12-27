# Release preparation

- Replace `psy/psysh` `dev-main` in the root and `src/tinker` manifests with the first stable release containing PsySH #951–#954 and #972. The latest stable release, v0.12.24, predates those changes.

- Remove the `rybakit/msgpack` `>=0.12` conflict from the root and `src/broadcasting` manifests once `ably/ably-php` and `ably/pubsub-server` support `rybakit/msgpack` 0.12 ([ably/ably-php#239](https://github.com/ably/ably-php/issues/239)).

- Bump `symfony/console` from `^8.2.2` to the first tagged release containing [symfony/console@799981a8](https://github.com/symfony/console/commit/799981a8eb491fa8dda3ba1c72394ec03ec2675b) (handling failed `pcntl_signal()` registration in `TerminalInputHelper`) across the root and split manifests.
