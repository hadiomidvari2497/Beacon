//go:build !windows && !linux

package main

import (
	"fmt"
	"os"
)

func main() {
	fmt.Fprintln(os.Stderr, "beacon-agent runs on Windows and Linux. Build with GOOS=windows or GOOS=linux.")
	os.Exit(2)
}
