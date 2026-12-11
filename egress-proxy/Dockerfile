# syntax=docker/dockerfile:1.10
# browser-egress-proxy: the egress proxy of the browser renderer's session pods (README.md).
# Build stage pinned by digest: golang:1.24-bookworm (multi-arch index digest). The build runs go vet and the tests.
FROM golang:1.24-bookworm@sha256:1a6d4452c65dea36aac2e2d606b01b4a029ec90cc1ae53890540ce6173ea77ac AS build
WORKDIR /src
COPY go.mod ./
COPY *.go ./
ENV CGO_ENABLED=0 GOFLAGS=-trimpath
RUN go vet ./... && go test -count=1 ./... && go build -ldflags='-s -w' -o /out/browser-egress-proxy .

# Final stage pinned by digest: gcr.io/distroless/static-debian12:nonroot (multi-arch index digest). No shell.
FROM gcr.io/distroless/static-debian12:nonroot@sha256:afa5c872c891853ca7fcf1f12c3edb23f7eeef36189728842dd51042ff57f7ab
COPY --from=build /out/browser-egress-proxy /browser-egress-proxy
USER 65532:65532
EXPOSE 3128 3129
ENTRYPOINT ["/browser-egress-proxy"]
