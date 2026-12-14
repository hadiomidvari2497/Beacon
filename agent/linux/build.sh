#!/usr/bin/env bash
# Builds the static Linux agent binaries into dist/ (amd64 and arm64). Needs: go >= 1.24.
# Dependencies are vendored, so no network access is required.
set -euo pipefail
cd "$(dirname "$0")"

VERSION="${1:-$(cat ../VERSION)}"
mkdir -p dist

echo "==> Testing"
(cd ../go && go vet ./... && go test ./...)

for arch in amd64 arm64; do
  echo "==> Building beacon-agent ${VERSION} (linux/${arch})"
  (cd ../go && GOOS=linux GOARCH="${arch}" CGO_ENABLED=0 go vet ./... \
    && GOOS=linux GOARCH="${arch}" CGO_ENABLED=0 go build -trimpath \
         -ldflags "-s -w -X main.version=${VERSION}" -o "../linux/dist/beacon-agent-linux-${arch}" ./cmd/beacon-agent)
done

(cd dist && sha256sum beacon-agent-linux-amd64 beacon-agent-linux-arm64 | tee SHA256SUMS)
