package health

import "testing"

func TestSnapshotIsACopyAndNilStoreIsSafe(t *testing.T) {
	s := New()
	s.Set("a", 1)
	snap := s.Snapshot()
	s.Set("a", 2)
	if snap["a"] != 1 {
		t.Fatal("snapshot must not change afterwards")
	}
	var nilStore *Store
	nilStore.Set("x", 1)
	if len(nilStore.Snapshot()) != 0 {
		t.Fatal("nil store")
	}
}
