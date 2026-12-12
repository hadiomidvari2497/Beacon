#!/usr/bin/env bash
# Builds dist/BeaconAgentSetup.exe (wizard installer) from source. Needs: go >= 1.24, makensis (NSIS 3).
# Dependencies are vendored, so no network access is required.
set -euo pipefail
cd "$(dirname "$0")"

VERSION="${1:-$(cat ../VERSION)}"
mkdir -p dist

echo "==> Testing portable packages"
(cd ../go && go vet ./... && go test ./...)

echo "==> Building beacon-agent.exe ${VERSION} (windows/amd64)"
(cd ../go && GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go vet ./... \
  && GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go build -trimpath \
       -ldflags "-s -w -X main.version=${VERSION}" -o ../windows/dist/beacon-agent.exe ./cmd/beacon-agent)

echo "==> Building the installer"
(cd installer && makensis -V2 -DVERSION="${VERSION}" beacon-agent.nsi)

sha256sum dist/BeaconAgentSetup.exe
