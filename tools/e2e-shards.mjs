// Approximate seconds per file from the CI blob reports (#201, runs 333–340).
// Only record outliers: for other files, including new ones, estimate by test count.
const seconds = new Map([
  ['a11y.spec.js', 16],
  ['bricklink-numbers.spec.js', 11],
  ['catalog.spec.js', 8],
  ['download.spec.js', 30],
  ['health-load.spec.js', 99],
  ['model.spec.js', 16],
  ['modes.spec.js', 8],
  ['queue.spec.js', 9],
  ['thumbnails.spec.js', 24],
  ['viewer.spec.js', 49],
]);

export default class BalanceShards {
  async preprocess({ config, suite, testRun }) {
    if (!config.shard) return;
    const { current, total } = config.shard;
    const loads = Array(total).fill(0);
    const files = suite.suites.flatMap((project) => project.suites.map((file) => ({
      file,
      cost: seconds.get(file.title) ?? file.allTests().length * 0.6,
    })));

    // All runners see the same ordered suites before Playwright applies --shard.
    // Place the longest files first. Keep their hooks and test order intact.
    testRun.skipSharding();
    for (const { file, cost } of files.sort((a, b) => b.cost - a.cost)) {
      const index = loads.indexOf(Math.min(...loads));
      loads[index] += cost;
      if (index + 1 !== current) testRun.exclude(file);
    }
  }
}
