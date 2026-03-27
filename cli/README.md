# SealLayer CLI (Go)

Standalone CLI for SealLayer backend API.

## Commands

- `seallayer health`
- `seallayer status <batch_id>`
- `seallayer seal-hash <sha256> [--wait]`
- `seallayer seal-file <path> [--wait]`
- `seallayer seal-text <text|--stdin> [--wait]`

## Build

```bash
go build -o seallayer ./cmd/seallayer
```

## Cross-Platform Build Examples

```bash
# Linux amd64
GOOS=linux GOARCH=amd64 go build -o dist/seallayer-linux-amd64 ./cmd/seallayer
# Linux arm64
GOOS=linux GOARCH=arm64 go build -o dist/seallayer-linux-arm64 ./cmd/seallayer
# Windows amd64
GOOS=windows GOARCH=amd64 go build -o dist/seallayer-windows-amd64.exe ./cmd/seallayer
# macOS amd64
GOOS=darwin GOARCH=amd64 go build -o dist/seallayer-darwin-amd64 ./cmd/seallayer
# macOS arm64
GOOS=darwin GOARCH=arm64 go build -o dist/seallayer-darwin-arm64 ./cmd/seallayer
```

