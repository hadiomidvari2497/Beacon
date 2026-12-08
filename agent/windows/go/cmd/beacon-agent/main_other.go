//go:build !windows

package main

import (
	"fmt"
	"os"
)

func main() {
	fmt.Fprintln(os.Stderr, "beacon-agent runs on Windows only. Build with GOOS=windows.")
	os.Exit(2)
}
