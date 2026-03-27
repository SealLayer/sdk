# Release Guide

## Versioning

- Use SemVer (`major.minor.patch`)
- Keep SDK versions aligned when contract changes.

## Pre-release Checklist

1. Contract docs updated (`specs/contract.md`, `specs/errors.md`)
2. Python mock tests pass
3. Node tests pass
4. PHP test script passes
5. CLI builds successfully on current platform
6. Changelog updated

## Monorepo to Public Repos

Phase 1 (current): develop in monorepo under `sdk/`.

Phase 2:

- split to:
  - `seallayer-sdk-python`
  - `seallayer-sdk-node`
  - `seallayer-sdk-php`
  - `seallayer-cli`
- preserve contract docs in each repo
- tag first stable release (`v1.0.0`) after API stability review

## Go CLI Cross-platform Build

From `sdk/cli`:

```bash
GOOS=windows GOARCH=amd64 go build -o dist/seallayer-windows-amd64.exe ./cmd/seallayer
GOOS=linux GOARCH=amd64 go build -o dist/seallayer-linux-amd64 ./cmd/seallayer
GOOS=linux GOARCH=arm64 go build -o dist/seallayer-linux-arm64 ./cmd/seallayer
GOOS=darwin GOARCH=amd64 go build -o dist/seallayer-darwin-amd64 ./cmd/seallayer
GOOS=darwin GOARCH=arm64 go build -o dist/seallayer-darwin-arm64 ./cmd/seallayer
```

