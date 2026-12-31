// Use the server's free count, which also accounts for seats in checkout and pending moves.
export function availabilityLevel(group) {
    if (!group.active) return 'closed';
    const free = Number(group.free);
    if (!Number.isFinite(free) || free <= 0) return 'full';
    return free === 1 || free <= Number(group.capacity) * .2 ? 'low' : 'available';
}
