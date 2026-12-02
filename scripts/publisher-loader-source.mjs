// Keep future auction support in source control, outside every publisher bundle.
export function publisherLoaderSource(source) {
    const marker = 'const INCLUDE_PREBID_ENGINE = true;';
    if (source.split(marker).length !== 2) throw new Error('Expected one loader feature declaration');
    const futureEngine = /^    \/\/ #region future-prebid$[\s\S]*?^    \/\/ #endregion future-prebid\n/gm;
    if ([...source.matchAll(futureEngine)].length !== 4) throw new Error('Incomplete legacy engine regions');
    return source.replace(futureEngine, '').replace(marker, 'const INCLUDE_PREBID_ENGINE = false;');
}
