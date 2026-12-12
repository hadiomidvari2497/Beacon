module beaconagent

go 1.24

require golang.org/x/sys v0.30.0

// golang.org/x is not reachable from every build host; GitHub hosts the identical module.
replace golang.org/x/sys => github.com/golang/sys v0.30.0
