// Load data from the API with loading / error / pull-to-refresh state. Re-runs when the screen is focused again.
import { useFocusEffect } from 'expo-router';
import { useCallback, useRef, useState } from 'react';
import { api } from './api';

export function useApi<T>(path: string | null) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback(async (isRefresh = false) => {
    if (!path) return;
    const mine = ++seq.current;
    isRefresh ? setRefreshing(true) : setLoading((l) => l && data === null);
    try {
      const res = await api<T>(path);
      if (mine === seq.current) { setData(res); setError(null); }
    } catch (e: any) {
      if (mine === seq.current) setError(e.message);
    } finally {
      if (mine === seq.current) { setLoading(false); setRefreshing(false); }
    }
  }, [path]); // eslint-disable-line react-hooks/exhaustive-deps

  useFocusEffect(useCallback(() => { load(); }, [load]));

  return { data, setData, error, loading, refreshing, reload: () => load(false), refresh: () => load(true) };
}
