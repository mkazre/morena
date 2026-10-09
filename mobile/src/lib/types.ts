// Shapes returned by the Morena API (only the fields the app uses).
export type Lead = {
  id: number; name: string; phone: string | null; email: string | null; interest: string | null; source_label: string; agent: string | null;
  status: string; created_at: string; score: number; marketing_consent: boolean; last_contacted_at: string | null;
};

export type Deal = {
  id: number; property: string; value: number; stage: string | null; stage_id: number | null; status: string; agent: string | null;
  commission: number | null; my_commission: number | null; expected_close_date: string | null; days_in_stage: number | null; created_at: string;
};

export type Task = {
  id: number; title: string; notes: string | null; priority: 'low' | 'normal' | 'high'; due_at: string | null; done: boolean;
  overdue: boolean; assignee: string | null; related: { type: string; label: string; url: string } | null;
};

export type Appointment = {
  id: number; type: string; title: string; status: string; starts_at: string; ends_at: string; location: string | null;
  agent: string | null; attendee_name: string | null; attendee_phone: string | null; notes: string | null;
};
