import { api } from '../services/api';
import { getToken } from '../services/tokenStorage';

export function useReporter(): { report: (message: string) => void } {
  return {
    report: (message: string) => {
      if (getToken() !== null) void api.post('/telemetry', { message });
    },
  };
}
