export const APP_BASE_PATH = (() => {
  const value = document.querySelector('meta[name="app-base-path"]')?.getAttribute('content') || '';
  return value.replace(/\/index\.php\/?$/, '').replace(/\/$/, '');
})();
export const appUrl = (path: string) => `${APP_BASE_PATH}/${path.replace(/^\/+/, '')}`;
const API_BASE = (import.meta.env.VITE_API_BASE_URL || appUrl('/api')).replace(/\/$/, '');

export type ApiError = Error & { status?: number; code?: string; details?: any };
export type Page<T> = { data: T[]; current_page?: number; last_page?: number; total?: number };
export type Context = { organization_id: string; organization_name: string; role: string; permissions?: Record<string, boolean>; student_id?: string };

const keys = { token: 'schoolyar.token', organization: 'schoolyar.organization', role: 'schoolyar.role', user: 'schoolyar.user', contexts: 'schoolyar.contexts' };
const notifyCustomizationContextChanged = () => { if (typeof window !== 'undefined') window.dispatchEvent(new Event('schoolyar:customization-context-changed')); };

export function session() {
  try {
    return {
      token: sessionStorage.getItem(keys.token), organizationId: sessionStorage.getItem(keys.organization),
      role: sessionStorage.getItem(keys.role), user: JSON.parse(sessionStorage.getItem(keys.user) || 'null'),
      contexts: JSON.parse(sessionStorage.getItem(keys.contexts) || '[]') as Context[],
    };
  } catch { return { token: null, organizationId: null, role: null, user: null, contexts: [] as Context[] }; }
}

export function setSession(token: string, user: any, contexts: Context[], organizationId?: string, role?: string) {
  sessionStorage.setItem(keys.token, token);
  sessionStorage.setItem(keys.user, JSON.stringify(user || {}));
  sessionStorage.setItem(keys.contexts, JSON.stringify(contexts || []));
  if (organizationId) sessionStorage.setItem(keys.organization, organizationId); else sessionStorage.removeItem(keys.organization);
  if (role) sessionStorage.setItem(keys.role, role); else sessionStorage.removeItem(keys.role);
  notifyCustomizationContextChanged();
}
export function setContext(organizationId: string, role: string) {
  sessionStorage.setItem(keys.organization, organizationId); sessionStorage.setItem(keys.role, role);
  notifyCustomizationContextChanged();
}
export function clearContext() {
  sessionStorage.removeItem(keys.organization);
  sessionStorage.removeItem(keys.role);
  notifyCustomizationContextChanged();
}
export function clearSession() { Object.values(keys).forEach((key) => sessionStorage.removeItem(key)); notifyCustomizationContextChanged(); }

async function downloadPrivate(path:string):Promise<Blob>{
  const current=session();const headers=new Headers({Accept:'application/octet-stream'});
  if(current.token)headers.set('Authorization',`Bearer ${current.token}`);if(current.organizationId)headers.set('X-Organization-ID',current.organizationId);if(current.role)headers.set('X-Organization-Role',current.role);
  const response=await fetch(`${API_BASE}${path}`,{headers,credentials:'same-origin'});if(!response.ok)throw new Error('دریافت فایل مجاز یا ممکن نیست.');return response.blob();
}
export async function downloadAttachment(id: string): Promise<Blob> { return downloadPrivate(`/attachments/${id}`); }
export async function downloadMyGradeReportCsv(id: string): Promise<Blob> { return downloadPrivate(`/gradebook/my-reports/${encodeURIComponent(id)}/csv`); }
export async function downloadGradebookSnapshotCsv(id: string): Promise<Blob> { return downloadPrivate(`/gradebook/reports/${encodeURIComponent(id)}/csv`); }
export async function downloadMyGradeReportXlsx(id: string): Promise<Blob> { return downloadPrivate(`/gradebook/my-reports/${encodeURIComponent(id)}/xlsx`); }
export async function downloadGradebookSnapshotXlsx(id: string): Promise<Blob> { return downloadPrivate(`/gradebook/reports/${encodeURIComponent(id)}/xlsx`); }
export async function downloadDisciplineXlsx(filters:Record<string,string>={}): Promise<Blob> { return downloadPrivate(`/admin/discipline/records/export-xlsx${Object.keys(filters).length?`?${new URLSearchParams(filters)}`:''}`); }
export async function downloadAuditEventsXlsx(filters:Record<string,string>={}): Promise<Blob> { return downloadPrivate(`/admin/audit-events/export-xlsx${Object.keys(filters).length?`?${new URLSearchParams(filters)}`:''}`); }
export async function downloadExamResultsXlsx(id:string):Promise<Blob>{return downloadPrivate(`/exams/${encodeURIComponent(id)}/results/export-xlsx`);}
export async function downloadGradePolicyDocument(id: string): Promise<Blob> { return downloadPrivate(`/admin/gradebook/policies/${encodeURIComponent(id)}/source-document`); }
export async function downloadDisciplineCsv(): Promise<Blob> { return downloadPrivate('/admin/discipline/records/export'); }

export async function api<T = any>(path: string, options: RequestInit = {}): Promise<T> {
  const current = session(); const headers = new Headers(options.headers || {});
  headers.set('Accept', 'application/json');
  if (options.body && !(options.body instanceof FormData)) headers.set('Content-Type', 'application/json');
  if (current.token) headers.set('Authorization', `Bearer ${current.token}`);
  if (current.organizationId) headers.set('X-Organization-ID', current.organizationId);
  if (current.role) headers.set('X-Organization-Role', current.role);
  const response = await fetch(`${API_BASE}${path.startsWith('/') ? path : `/${path}`}`, { ...options, headers, credentials: 'same-origin' });
  if (response.status === 204) return undefined as T;
  const type = response.headers.get('content-type') || '';
  const payload = type.includes('application/json') ? await response.json() : await response.text();
  if (!response.ok) {
    const err = new Error(typeof payload === 'object' ? payload.message || 'درخواست انجام نشد.' : 'درخواست انجام نشد.') as ApiError;
    err.status = response.status;
    if (typeof payload === 'object') { err.code = payload.code; err.details = payload.errors || payload; }
    throw err;
  }
  return payload as T;
}
const post = (body: any, method = 'POST') => ({ method, body: JSON.stringify(body) });

export const schoolApi = {
  platformDemoSettings: () => api<any>('/platform/demo-settings'),
  savePlatformDemoSettings: (data:any) => api<any>('/platform/demo-settings',post(data,'PUT')),
  importDemoWorkspace: () => api<any>('/platform/demo-workspace/import',post({})),
  removeDemoWorkspace: () => api<any>('/platform/demo-workspace',{method:'DELETE'}),
  resetDemoWorkspace: () => api<any>('/platform/demo-workspace/reset',post({})),
  platformUpdaterStatus: () => api<any>('/platform/updater'),
  prepareUpdateUpload: (file:File) => {const body=new FormData();body.append('package',file);return api<any>('/platform/updater/upload',{method:'POST',body})},
  prepareUpdateDownload: (url:string) => api<any>('/platform/updater/download',post({url})),
  applyPreparedUpdate: (sha256:string,confirmBackup:boolean) => api<any>('/platform/updater/apply',post({sha256,confirm_backup:confirmBackup,confirm_text:'UPDATE'})),
  platformUsers: (q='') => api<Page<any>>(`/platform/users${q?`?q=${encodeURIComponent(q)}`:''}`),
  login: (identifier: string, password: string, organization_id?: string) => api<any>('/auth/login', post({ identifier, password, organization_id })),
  me: () => api<any>('/auth/me'), logout: () => api('/auth/logout', post({})),
  changePassword: (body: any) => api('/auth/change-password', post(body)),
  requestPhoneChange: (new_phone:string) => api<any>('/auth/phone/change/request', post({new_phone})),
  confirmPhoneChange: (data:any) => api<any>('/auth/phone/change/confirm', post(data)),
  requestOtp: (phone: string, purpose: string) => api<any>('/auth/otp/request', post({ phone, purpose })),
  verifyOtp: (challenge_id: string, code: string) => api<any>('/auth/otp/verify', post({ challenge_id, code })),
  selectOtpAccount: (challenge_id: string, national_id: string) => api<any>('/auth/otp/select-account', post({ challenge_id, national_id })),
  resetPasswordWithOtp: (data: any) => api<any>('/auth/password/reset', post(data)),
  registerFamily: (payload: any, documents:{file:File;document_type:string;student_index:number}[] = []) => {if(!documents.length)return api<any>('/registrations/family',post(payload));const body=new FormData();body.append('payload',JSON.stringify(payload));documents.forEach((document,index)=>{body.append(`documents[${index}][file]`,document.file);body.append(`documents[${index}][document_type]`,document.document_type);body.append(`documents[${index}][student_index]`,String(document.student_index))});return api<any>('/registrations/family',{method:'POST',body});},
  myRegistration: () => api<any>('/family/registration'),
  familyDocuments: (id:string) => api<any>(`/family/registration/${id}/documents`),
  uploadFamilyDocument: (id:string,file:File,document_type:string,student_id?:string) => {const body=new FormData();body.append('file',file);body.append('document_type',document_type);if(student_id)body.append('student_id',student_id);return api<any>(`/family/registration/${id}/documents`,{method:'POST',body});},
  downloadFamilyDocument: (familyId:string,documentId:string) => downloadPrivate(`/family/registration/${familyId}/documents/${documentId}/download`),
  deleteFamilyDocument: (familyId:string,documentId:string) => api<any>(`/family/registration/${familyId}/documents/${documentId}`,{method:'DELETE'}),
  submitFamilyAppeal: (id:string,reason:string) => api<any>(`/family/registration/${id}/appeals`,post({reason})),
  familyAppeals: (id:string) => api<any>(`/family/registration/${id}/appeals`),
  requestFamilyChanges: (id:string,data:any) => api<any>(`/family/registration/${id}/changes`,post(data)),
  familyChangeRequests: (id:string) => api<any>(`/family/registration/${id}/changes`),
  familyAppealQueue: () => api<any>('/admin/family-appeals?status=active'),
  resolveFamilyAppeal: (id:string,data:any) => api<any>(`/admin/family-appeals/${id}`,post(data,'PATCH')),
  familyChangeQueue: () => api<any>('/admin/family-change-requests?status=pending'),
  resolveFamilyChange: (id:string,data:any) => api<any>(`/admin/family-change-requests/${id}`,post(data,'PATCH')),
  familyDocumentQueue: (page=1) => api<any>(`/admin/family-documents?status=pending&page=${page}`),
  reviewFamilyDocument: (id:string,data:any) => api<any>(`/admin/family-documents/${id}`,post(data,'PATCH')),
  resubmitRegistration: (id: string, payload: any) => api<any>(`/family/registration/${id}`, post(payload, 'PUT')),
  claimGuardian: (payload: any) => api<any>('/auth/guardian/claim', post(payload)),
  students: (page = 1) => api<Page<any>>(`/students?page=${page}`),
  classroom: (page = 1) => api<Page<any>>(`/admin/classrooms?page=${page}`),
  classroomOptions: (type:'students'|'teachers',q='') => api<Page<any>>(`/admin/classroom-options?type=${type}${q?`&q=${encodeURIComponent(q)}`:''}`),
  disciplineVisibility: () => api<any>('/admin/discipline/visibility'),
  saveDisciplineVisibility: (data:any) => api<any>('/admin/discipline/visibility',post(data,'PUT')),
  disciplineStudentOptions: (q:string) => api<any>(`/admin/discipline/students?q=${encodeURIComponent(q)}`),
  disciplineAnalytics: (filters:{from:string;to:string;classroom_id?:string}) => {const params=new URLSearchParams({from:filters.from,to:filters.to});if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);return api<any>(`/admin/discipline/analytics?${params.toString()}`);},
  nutritionMenus: () => api<any>('/nutrition/menus'),
  nutritionStudents: () => api<any>('/nutrition/students'),
  nutritionMyOrders: () => api<any>('/nutrition/my-orders'),
  nutritionAdminMenus: (status='all') => api<any>(`/admin/nutrition/menus?status=${encodeURIComponent(status)}`),
  createNutritionMenu: (data:any) => api<any>('/admin/nutrition/menus',post(data)),
  updateNutritionMenu: (id:string,data:any) => api<any>(`/admin/nutrition/menus/${encodeURIComponent(id)}`,post(data,'PATCH')),
  updateNutritionMenuStatus: (id:string,status:string) => api<any>(`/admin/nutrition/menus/${encodeURIComponent(id)}/status`,post({status},'PATCH')),
  createNutritionOrder: (menuId:string,studentId:string) => api<any>(`/nutrition/menus/${encodeURIComponent(menuId)}/orders`,post({student_id:studentId})),
  cancelNutritionOrder: (id:string) => api<any>(`/nutrition/my-orders/${encodeURIComponent(id)}`,post({},'PATCH')),
  nutritionOrderQueue: (status='reserved') => api<any>(`/admin/nutrition/orders?status=${encodeURIComponent(status)}`),
  updateNutritionOrderStatus: (id:string,status:string) => api<any>(`/admin/nutrition/orders/${encodeURIComponent(id)}`,post({status},'PATCH')),
  disciplineRecords: (student_id?:string, status?:string, page=1) => { const q=new URLSearchParams(); if(student_id) q.set('student_id',student_id); if(status) q.set('status',status); q.set('page',String(page)); return api<any>(`/discipline/records?${q.toString()}`); },
  disciplinePrintData: () => api<any>('/admin/discipline/records/print-data'),
  disciplineMyAppeals: () => api<any>('/discipline/my-appeals'),
  submitDisciplineAppeal: (recordId:string,reason:string) => api<any>(`/discipline/records/${encodeURIComponent(recordId)}/appeals`,post({reason})),
  disciplineAppealQueue: (status='pending') => api<any>(`/admin/discipline/appeals?status=${encodeURIComponent(status)}`),
  resolveDisciplineAppeal: (id:string,decision:'accepted'|'rejected',resolution:string) => api<any>(`/admin/discipline/appeals/${encodeURIComponent(id)}`,post({decision,resolution},'PATCH')),
  createDisciplineRecord: (data:any) => api<any>('/admin/discipline/records',post(data)),
  updateDisciplineRecord: (id:string,data:any) => api<any>(`/admin/discipline/records/${id}`,post(data,'PATCH')),
  archiveDisciplineRecord: (id:string,data:any) => api<any>(`/admin/discipline/records/${id}/archive`,post(data,'PATCH')),
  eraseDisciplineSensitiveRecord: (id:string,data:any) => api<any>(`/admin/discipline/records/${encodeURIComponent(id)}/sensitive-data`,post(data,'DELETE')),
  restoreDisciplineRecord: (id:string,data:any) => api<any>(`/admin/discipline/records/${id}/restore-archive`,post(data,'PATCH')),
  gradePeriods: (status:'active'|'archived'|'all'='active') => api<any>(`/admin/gradebook/periods?status=${status}`),
  createGradePeriod: (data:any) => api<any>('/admin/gradebook/periods',post(data)),
  updateGradePeriod: (id:string,data:any) => api<any>(`/admin/gradebook/periods/${id}`,post(data,'PUT')),
  archiveGradePeriod: (id:string) => api<any>(`/admin/gradebook/periods/${id}`,{method:'DELETE'}),
  gradePolicies: (academicYear?:string,status='active') => api<any>(`/admin/gradebook/policies?${new URLSearchParams({...(academicYear?{academic_year:academicYear}:{}),status}).toString()}`),
  gradebookClassrooms: () => api<any>('/gradebook/classrooms'),
  createGradePolicy: (data:any, sourceDocument?:File) => { if (!sourceDocument) return api<any>('/admin/gradebook/policies',post(data)); const body=new FormData(); body.append('payload',JSON.stringify(data)); body.append('source_document',sourceDocument); return api<any>('/admin/gradebook/policies',{method:'POST',body}); },
  verifyGradePolicy: (profileId:string,data:any) => api<any>(`/admin/gradebook/policies/${profileId}/verification`,post(data,'PATCH')),
  gradeAssessments: (filters:{classroom_id?:string;report_period_id?:string}={}) => {const params=new URLSearchParams();if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.report_period_id)params.set('report_period_id',filters.report_period_id);return api<any>(`/gradebook/assessments${params.size?`?${params}`:''}`);},
  createGradeAssessment: (data:any) => api<any>('/gradebook/assessments',post(data)),
  gradeEntries: (id:string) => api<any>(`/gradebook/assessments/${id}/entries`),
  saveGradeEntries: (id:string,data:any) => api<any>(`/gradebook/assessments/${id}/entries`,post(data,'PUT')),
  submitGradeAssessment: (id:string) => api<any>(`/gradebook/assessments/${id}/submit`,post({})),
  publishGradeAssessment: (id:string) => api<any>(`/admin/gradebook/assessments/${id}/publish`,post({})),
  reopenGradeAssessment: (id:string,reason:string) => api<any>(`/admin/gradebook/assessments/${id}/reopen`,post({reason})),
  gradeReport: (filters:{classroom_id:string;report_period_id:string;subject_code:string}) => api<any>(`/gradebook/report?${new URLSearchParams(filters)}`),
  publishGradeReport: (filters:{classroom_id:string;report_period_id:string;subject_code:string}) => api<any>('/admin/gradebook/reports/publish',post(filters)),
  reviewGradeReport: (id:string,decision:'approved'|'rejected',reason?:string) => api<any>(`/admin/gradebook/reports/${encodeURIComponent(id)}/review`,post({decision,reason})),
  gradeReportSnapshots: (filters:{classroom_id:string;report_period_id:string;subject_code:string}) => api<any>(`/gradebook/reports?${new URLSearchParams(filters)}`),
  myGradeReports: () => api<any>('/gradebook/my-reports'),
  gradeReportSnapshot: (id:string) => api<any>(`/gradebook/reports/${id}`),
  retentionPolicy: () => api<any>('/admin/privacy/retention-policy'),
  saveRetentionPolicy: (data: any) => api<any>('/admin/privacy/retention-policy', post(data, 'PUT')),
  sensitiveRetention: (page=1) => api<any>(`/admin/privacy/sensitive-retention?page=${page}`),
  proposeSensitiveRetention: (data:any) => api<any>('/admin/privacy/sensitive-retention/proposals',post(data)),
  decideSensitiveRetention: (id:string,data:any) => api<any>(`/admin/privacy/sensitive-retention/${encodeURIComponent(id)}/decision`,post(data,'PATCH')),
  sensitiveRetentionDryRun: () => api<any>('/admin/privacy/sensitive-retention/dry-run',post({})),
  placeSensitiveHold: (data:any) => api<any>('/admin/privacy/sensitive-retention/holds',post(data)),
  releaseSensitiveHold: (id:string,data:any) => api<any>(`/admin/privacy/sensitive-retention/holds/${encodeURIComponent(id)}/release`,post(data,'PATCH')),
  repeatedAbsencePolicy: () => api<any>('/admin/attendance/repeated-absence-policy'),
  saveRepeatedAbsencePolicy: (data:any) => api<any>('/admin/attendance/repeated-absence-policy',post(data,'PUT')),
  repeatedAbsenceAlerts: (filters:{classroom_id?:string;page?:number}={}) => {const params=new URLSearchParams();if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.page)params.set('page',String(filters.page));return api<any>(`/attendance/repeated-absence-alerts${params.size?`?${params}`:''}`);},
  repeatedAbsenceFollowups: (filters:{status?:string;page?:number;student_id?:string}={}) => {const params=new URLSearchParams();if(filters.status)params.set('status',filters.status);if(filters.page)params.set('page',String(filters.page));if(filters.student_id)params.set('student_id',filters.student_id);return api<any>(`/admin/attendance/repeated-absence-followups${params.size?`?${params}`:''}`);},
  createRepeatedAbsenceFollowup: (data:any) => api<any>('/admin/attendance/repeated-absence-followups',post(data)),
  updateRepeatedAbsenceFollowup: (id:string,data:any) => api<any>(`/admin/attendance/repeated-absence-followups/${encodeURIComponent(id)}`,post(data,'PATCH')),
  eraseSensitiveFollowup: (id:string,data:any) => api<any>(`/admin/attendance/repeated-absence-followups/${encodeURIComponent(id)}/sensitive-data`,post(data,'DELETE')),
  attendanceClassrooms: () => api<any>('/attendance/classrooms'),
  attendanceStatusDefinitions: (status='all',page=1) => api<any>(`/admin/attendance/status-definitions?status=${encodeURIComponent(status)}&page=${page}`),
  createAttendanceStatusDefinition: (data:any) => api<any>('/admin/attendance/status-definitions',post(data)),
  retireAttendanceStatusDefinition: (id:string) => api<any>(`/admin/attendance/status-definitions/${encodeURIComponent(id)}/retire`,post({},'PATCH')),
  attendanceReport: (filters:{from:string;to:string;classroom_id?:string;period_number?:string;page?:number}) => {const params=new URLSearchParams({from:filters.from,to:filters.to,page:String(filters.page||1),per_page:'100'});if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.period_number!==undefined&&filters.period_number!=='')params.set('period_number',filters.period_number);return api<any>(`/attendance/report?${params.toString()}`);},
  attendanceReportPrintData: (filters:{from:string;to:string;classroom_id?:string;period_number?:string}) => {const params=new URLSearchParams({from:filters.from,to:filters.to,per_page:'100'});if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.period_number)params.set('period_number',filters.period_number);return api<any>(`/attendance/report/print-data?${params.toString()}`);},
  downloadAttendanceReportXlsx: (filters:{from:string;to:string;classroom_id?:string;period_number?:string}) => {const params=new URLSearchParams({from:filters.from,to:filters.to});if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.period_number)params.set('period_number',filters.period_number);return downloadPrivate(`/attendance/report/export-xlsx?${params.toString()}`);},
  myAttendance: (page=1,student_id?:string) => {const params=new URLSearchParams({page:String(page),per_page:'100'});if(student_id)params.set('student_id',student_id);return api<any>(`/attendance/mine?${params.toString()}`);},
  saveAttendanceRoll: (data:any) => api<any>('/attendance/roll',post(data,'PUT')),
  libraryBooks: (q='',page=1) => api<any>(`/library/books?${new URLSearchParams({q,page:String(page)})}`),
  libraryMyLoans: (page=1,status='open') => api<any>(`/library/my-loans?${new URLSearchParams({page:String(page),per_page:'100',status})}`),
  libraryCreateBook: (data:any) => api<any>('/admin/library/books',post(data)),
  libraryUpdateBook: (id:string,data:any) => api<any>(`/admin/library/books/${id}`,post(data,'PATCH')),
  libraryCopies: (bookId:string) => api<any>(`/admin/library/books/${bookId}/copies?status=all`),
  libraryAddCopies: (bookId:string,barcodes:string[]) => api<any>(`/admin/library/books/${bookId}/copies`,post({barcodes})),
  libraryUpdateCopy: (id:string,status:string) => api<any>(`/admin/library/copies/${id}`,post({status},'PATCH')),
  libraryStudentOptions: (q:string,page=1) => api<any>(`/admin/library/students?${new URLSearchParams({q,page:String(page)})}`),
  libraryLoans: (status='open',page=1) => api<any>(`/admin/library/loans?${new URLSearchParams({status,page:String(page),per_page:'100'})}`),
  libraryIssue: (data:any) => api<any>('/admin/library/loans',post(data)),
  libraryRenew: (id:string,due_on:string) => api<any>(`/admin/library/loans/${id}/renew`,post({due_on})),
  libraryReturn: (id:string) => api<any>(`/admin/library/loans/${id}/return`,post({})),
  transportRoutes: () => api<any>('/admin/transport/routes'),
  transportMyAssignments: (on?:string,student_id?:string) => {const params=new URLSearchParams();if(on)params.set('on',on);if(student_id)params.set('student_id',student_id);return api<any>(`/transport/mine${params.size?`?${params.toString()}`:''}`);},
  transportVehicleList: () => api<any>('/admin/transport/vehicles'),
  transportVehicles: (data:any) => api<any>('/admin/transport/vehicles',post(data)),
  transportCreateRoute: (data:any) => api<any>('/admin/transport/routes',post(data)),
  transportUpdateRoute: (id:string,data:any) => api<any>(`/admin/transport/routes/${id}`,post(data,'PATCH')),
  transportDriverOptions: (q='') => api<any>(`/admin/transport/drivers${q?`?q=${encodeURIComponent(q)}`:''}`),
  transportStudentOptions: (q:string) => api<any>(`/admin/transport/students?q=${encodeURIComponent(q)}`),
  transportAssignStudent: (data:any) => api<any>('/admin/transport/assignments',post(data)),
  transportAssignments: (routeId:string,status='active') => api<any>(`/admin/transport/routes/${routeId}/assignments?status=${status}`),
  transportCancelAssignment: (id:string) => api<any>(`/admin/transport/assignments/${id}/cancel`,post({})),
  transportRoster: (routeId:string,serviceDate:string) => api<any>(`/admin/transport/roster?route_id=${encodeURIComponent(routeId)}&service_date=${encodeURIComponent(serviceDate)}`),
  transportRecordRoster: (assignmentId:string,serviceDate:string,status:string) => api<any>(`/admin/transport/roster/${assignmentId}`,post({service_date:serviceDate,status},'PUT')),
  currentTimetable: (academic_year?:string) => api<any>(`/timetable${academic_year?`?academic_year=${encodeURIComponent(academic_year)}`:''}`),
  timetableConfig: (academic_year:string) => api<any>(`/admin/timetable/config?academic_year=${encodeURIComponent(academic_year)}`),
  saveTimetableConfig: (data:any) => api<any>('/admin/timetable/config',post(data,'PUT')),
  timetableRuns: (academic_year:string) => api<any>(`/admin/timetable/runs?academic_year=${encodeURIComponent(academic_year)}`),
  generateTimetable: (academic_year:string) => api<any>('/admin/timetable/generate',post({academic_year})),
  timetableRun: (id:string) => api<any>(`/admin/timetable/runs/${id}`),
  publishTimetable: (id:string) => api<any>(`/admin/timetable/runs/${id}/publish`,post({})),
  updateTimetableEntry: (runId:string,entryId:string,data:any) => api<any>(`/admin/timetable/runs/${runId}/entries/${entryId}`,post(data,'PUT')), 
  createClassroom: (data:any) => api<any>('/admin/classrooms',post(data)),
  updateClassroom: (id:string,data:any) => api<any>(`/admin/classrooms/${id}`,post(data,'PUT')),
  previewRosterChange: (classroomId:string,data:{student_ids:string[];effective_on:string}) => api<any>(`/admin/classrooms/${classroomId}/roster/preview`,post(data)),
  applyRosterChange: (classroomId:string,data:{student_ids:string[];effective_on:string}) => api<any>(`/admin/classrooms/${classroomId}/roster/apply`,post({...data,confirm_text:'APPLY ROSTER'})),
  rosterChangeBatches: (filters:{classroom_id?:string;status?:'applied'|'rolled_back'}={}) => {const params=new URLSearchParams();if(filters.classroom_id)params.set('classroom_id',filters.classroom_id);if(filters.status)params.set('status',filters.status);return api<Page<any>>(`/admin/roster-batches${params.size?`?${params}`:''}`);},
  rollbackRosterChange: (batchId:string,effective_on:string) => api<any>(`/admin/roster-batches/${batchId}/rollback`,post({effective_on,confirm_text:'ROLLBACK ROSTER'})),
  student: (id: string) => api<any>(`/students/${id}`),
  sensitiveStudent: (id: string) => api<any>(`/admin/students/${id}/sensitive-profile`),
  reviewSensitiveStudent: (id: string, data: any) => api(`/admin/students/${id}/sensitive-profile`, post(data, 'PUT')),
  eraseSensitiveStudent: (id: string, data: any) => api<any>(`/admin/students/${encodeURIComponent(id)}/sensitive-profile`, post(data, 'DELETE')),
  resetStudentPassword: (id: string, reason?: string) => api<any>(`/students/${id}/reset-password`, post({ reason })),
  announcements: (page = 1) => api<Page<any>>(`/announcements?page=${page}`),
  managedAnnouncements: (page = 1) => api<Page<any>>(`/admin/announcements?page=${page}`),
  publishAnnouncement: (data: any) => api<any>('/announcements', post(data)),
  updateAnnouncement: (id: string, data: any) => api<any>(`/announcements/${id}`, post(data, 'PATCH')),
  deleteAnnouncement: (id: string) => api<any>(`/announcements/${id}`, { method: 'DELETE' }),
  calendar: (from?: string, to?: string) => api<any>(`/calendar${from || to ? `?${new URLSearchParams({ ...(from ? { from } : {}), ...(to ? { to } : {}) }).toString()}` : ''}`),
  notifications: (page = 1) => api<Page<any>>(`/notifications?page=${page}`),
  markNotificationRead: (id: string) => api(`/notifications/${id}/read`, post({})),
  invoices: (page = 1) => api<Page<any>>(`/invoices?page=${page}`),
  invoiceStudents: (q='',page=1) => api<Page<any>>(`/admin/invoice-students?page=${page}${q?`&q=${encodeURIComponent(q)}`:''}`),
  createInvoice: (data: any) => api<any>('/invoices', post(data)),
  invoice: (id: string) => api<any>(`/invoices/${id}`),
  checkout: (invoiceId: string, provider: string, idempotencyKey: string) => api<any>(`/payments/invoices/${invoiceId}/checkout`, { ...post({ provider }), headers: { 'Idempotency-Key': idempotencyKey } }),
  paymentStatus: (id: string) => api<any>(`/payments/${id}/status`),
  adminPayments: () => api<Page<any>>('/admin/payments'),
  reconcile: (id: string) => api(`/admin/payments/${id}/reconcile`, post({})),
  conversations: (page = 1) => api<Page<any>>(`/conversations?page=${page}`),
  eligibleConversationMembers: (q='') => api<Page<any>>(`/conversation-members/eligible${q?`?q=${encodeURIComponent(q)}`:''}`),
  messages: (id: string, q = '') => api<Page<any>>(`/conversations/${id}/messages${q ? `?q=${encodeURIComponent(q)}` : ''}`),
  sendMessage: (id: string, body: string, attachments: string[] = []) => api<any>(`/conversations/${id}/messages`, post({ body, attachments })),
  editMessage: (id: string, body: string) => api<any>(`/messages/${id}`, post({ body }, 'PATCH')),
  deleteMessage: (id: string) => api(`/messages/${id}`, { method: 'DELETE' }),
  removeMessageAttachment: (message:string,attachment:string) => api<any>(`/messages/${message}/attachments/${attachment}`,{method:'DELETE'}),
  createConversation: (data: any) => api<any>('/conversations', post(data)),
  addConversationMembers: (id: string, participant_ids: string[]) => api<any>(`/conversations/${id}/members`, post({ participant_ids })),
  removeConversationMember: (id: string, userId: string) => api<any>(`/conversations/${id}/members/${userId}`, { method: 'DELETE' }),
  transferConversationOwnership: (id:string,user_id:string) => api<any>(`/conversations/${id}/owner`,post({user_id},'PATCH')),
  leaveConversation: (id:string) => api<any>(`/conversations/${id}/leave`,post({})),
  reportMessage: (id: string, reason: string) => api<any>(`/messages/${id}/report`, post({ reason })),
  messageReports: (status = 'open') => api<any>(`/admin/message-reports?status=${encodeURIComponent(status)}`),
  reviewMessageReport: (id: string, status: 'resolved' | 'dismissed', resolution_note: string) => api<any>(`/admin/message-reports/${id}`, post({ status, resolution_note }, 'PATCH')),
  markConversationRead: (id: string) => api(`/conversations/${id}/read`, post({})),
  lockConversation: (id: string, locked: boolean) => api(`/conversations/${id}/lock`, post({ locked }, 'PATCH')),
  notes: (page = 1) => api<Page<any>>(`/notes?page=${page}`), createNote: (data: any) => api<any>('/notes', post(data)),
  updateNote: (id: string, data: any) => api<any>(`/notes/${id}`, post(data, 'PATCH')),
  deleteNote: (id: string) => api(`/notes/${id}`, { method: 'DELETE' }),
  reminders: () => api<Page<any>>('/reminders'), createReminder: (data: any) => api<any>('/reminders', post(data)),
  cancelReminder: (id: string) => api(`/reminders/${id}`, { method: 'DELETE' }),
  courses: (page = 1) => api<Page<any>>(`/courses?page=${page}`),
  course: (id: string, student_id?: string) => api<any>(`/courses/${id}${student_id ? `?student_id=${encodeURIComponent(student_id)}` : ''}`),
  courseAnalytics: (id: string) => api<any>(`/courses/${id}/analytics`),
  courseRevisions: (id: string, page = 1) => api<any>(`/courses/${id}/revisions?page=${page}`),
  restoreCourseRevision: (id: string, revision: string) => api<any>(`/courses/${id}/revisions/${revision}/restore`, post({})),
  createCourse: (data: any) => api<any>('/courses', post(data)),
  updateCourse: (id: string, data: any) => api<any>(`/courses/${id}`, post(data, 'PATCH')),
  deleteCourse: (id: string) => api<any>(`/courses/${id}`, post({}, 'DELETE')),
  addCourseLesson: (id: string, data: any) => api<any>(`/courses/${id}/lessons`, post(data)),
  uploadCourseLessonAttachment: (course: string, lesson: string, file: File) => { const body = new FormData(); body.append('file', file); return api<any>(`/courses/${course}/lessons/${lesson}/attachments`, { method: 'POST', body }); },
  deleteCourseLessonAttachment: (course: string, lesson: string, attachment: string) => api<any>(`/courses/${course}/lessons/${lesson}/attachments/${attachment}`, { method: 'DELETE' }),
  updateCourseLesson: (id: string, lesson: string, data: any) => api<any>(`/courses/${id}/lessons/${lesson}`, post(data, 'PATCH')),
  deleteCourseLesson: (id: string, lesson: string) => api<any>(`/courses/${id}/lessons/${lesson}`, post({}, 'DELETE')),
  publishCourse: (id: string) => api(`/courses/${id}/publish`, post({})),
  enrollCourse: (id: string, student_ids: string[]) => api(`/courses/${id}/enrollments`, post({ student_ids })),
  lessonProgress: (course: string, lesson: string, completed: boolean, student_id?: string) => api(`/courses/${course}/lessons/${lesson}/progress`, post({ completed, ...(student_id ? { student_id } : {}) })),
  courseAssignments: (course: string, student_id?: string) => api<any>(`/courses/${course}/assignments${student_id ? `?student_id=${encodeURIComponent(student_id)}` : ''}`),
  createAssignment: (course: string, data: any) => api<any>(`/courses/${course}/assignments`, post(data)),
  updateAssignment: (course: string, id: string, data: any) => api<any>(`/courses/${course}/assignments/${id}`, post(data, 'PATCH')),
  deleteAssignment: (course: string, id: string) => api<any>(`/courses/${course}/assignments/${id}`, { method: 'DELETE' }),
  publishAssignment: (course: string, id: string) => api<any>(`/courses/${course}/assignments/${id}/publish`, post({})),
  assignmentSubmissions: (course: string, id: string) => api<any>(`/courses/${course}/assignments/${id}/submissions`),
  submitAssignment: (id: string, data: any) => api<any>(`/assignments/${id}/submit`, post(data)),
  gradeAssignment: (id: string, data: any) => api<any>(`/assignment-submissions/${id}/grade`, post(data)),
  exams: (page = 1) => api<any>(`/exams?page=${page}`),
  uploadExamQuestionAsset: (file: File, alt = '') => { const body = new FormData(); body.append('file', file); body.append('alt', alt); return api<any>('/exams/assets', { method: 'POST', body }); },
  createExam: (data: any) => api<any>('/exams', post(data)),
  getExam: (id: string) => api<any>(`/exams/${id}`),
  updateExam: (id: string, data: any) => api<any>(`/exams/${id}`, post(data, 'PATCH')),
  previewExamSpreadsheet: (file: File) => { const body = new FormData(); body.append('file', file); return api<any>('/exams/import/preview', { method: 'POST', body }); },
  importExamSpreadsheet: (file: File) => { const body = new FormData(); body.append('file', file); return api<any>('/exams/import', { method: 'POST', body }); },
  publishExam: (id: string) => api(`/exams/${id}/publish`, post({})),
  setExamGuestAccess: (id: string, enabled: boolean) => api<any>(`/exams/${id}/guest-access`, post({ enabled }, 'PATCH')),
  guestExamInfo: (shareToken: string) => api<any>(`/public/exams/${encodeURIComponent(shareToken)}`),
  startGuestExam: (shareToken: string, first_name: string, last_name: string) => api<any>(`/public/exams/${encodeURIComponent(shareToken)}/attempts`, post({ first_name, last_name })),
  navigateGuestExam: (id: string, token: string, action: string, question_index?: number) => api<any>(`/public/exam-attempts/${id}/navigate`, { ...post({ action, ...(question_index === undefined ? {} : { question_index }) }), headers: { 'X-Exam-Attempt-Token': token } }),
  guestExamAttempt: (id: string, token: string) => api<any>(`/public/exam-attempts/${id}`, { headers: { 'X-Exam-Attempt-Token': token } }),
  saveGuestExamAnswer: (id: string, token: string, question_id: string, answer: any) => api<any>(`/public/exam-attempts/${id}/answers`, { ...post({ question_id, answer }, 'PUT'), headers: { 'X-Exam-Attempt-Token': token } }),
  submitGuestExam: (id: string, token: string) => api<any>(`/public/exam-attempts/${id}/submit`, { ...post({}), headers: { 'X-Exam-Attempt-Token': token } }),
  examResults: (id: string) => api<any>(`/exams/${id}/results`),
  examResultsPrintData: (id:string) => api<any>(`/exams/${encodeURIComponent(id)}/results/print-data`),
  myExamAttempts: (page = 1) => api<any>(`/my/exam-attempts?page=${page}`),
  guardianExamAttempts: (page = 1) => api<any>(`/my/guardian-exam-attempts?page=${page}`),
  gradeAttempt: (id: string, answers: any[]) => api(`/exam-attempts/${id}/grade`, post({ answers })),
  startExam: (id: string) => api<any>(`/exams/${id}/attempts`, post({})),
  navigateExam: (id: string, action: string, question_index?: number) => api<any>(`/exam-attempts/${id}/navigate`, post({ action, ...(question_index === undefined ? {} : { question_index }) })),
  saveAnswer: (id: string, question_id: string, answer: any) => api(`/exam-attempts/${id}/answers`, post({ question_id, answer }, 'PUT')),
  submitAttempt: (id: string) => api(`/exam-attempts/${id}/submit`, post({})),
  myExamAttempt: (id: string) => api<any>(`/exam-attempts/${id}`),
  auditEvents: (page = 1, filters: Record<string, string> = {}) => api<Page<any>>(`/admin/audit-events?page=${page}&${new URLSearchParams(filters).toString()}`),
  auditPrintData: (filters:Record<string,string>={}) => api<any>(`/admin/audit-events/print-data?${new URLSearchParams(filters).toString()}`),
  reportCatalog: () => api<any>('/reports'),
  reportOptions: (resource:'students'|'finance_students'|'courses'|'exams',q='',page=1) => api<any>(`/reports/options?resource=${resource}&page=${page}${q?`&q=${encodeURIComponent(q)}`:''}`),
  report: (type:string,filters:Record<string,string>={}) => api<any>(`/reports/${encodeURIComponent(type)}${Object.keys(filters).length?`?${new URLSearchParams(filters)}`:''}`),
  downloadReport: (type:string,filters:Record<string,string>={}) => downloadPrivate(`/reports/${encodeURIComponent(type)}/export-xlsx${Object.keys(filters).length?`?${new URLSearchParams(filters)}`:''}`),
  downloadReportCsv: (type:string,filters:Record<string,string>={}) => downloadPrivate(`/reports/${encodeURIComponent(type)}/export${Object.keys(filters).length?`?${new URLSearchParams(filters)}`:''}`),
  exportAuditEvents: (filters: Record<string, string> = {}) => api<string>(`/admin/audit-events/export?${new URLSearchParams(filters).toString()}`),
  registrations: (page = 1) => api<Page<any>>(`/admin/registrations?page=${page}`),
  approveRegistration: (id: string) => api(`/admin/registrations/${id}/approve`, post({})),
  rejectRegistration: (id: string, reason: string) => api(`/admin/registrations/${id}/reject`, post({ reason })),
  permissionCatalog: () => api<any>('/admin/permission-catalog'),
  memberships: (page = 1) => api<Page<any>>(`/admin/memberships?page=${page}`),
  resetUserPassword: (id: string, reason?: string) => api<any>(`/admin/users/${id}/reset-password`, post({ reason })),
  createMembership: (data: any) => api<any>('/admin/memberships', post(data)),
  updateMembership: (id: string, data: any) => api(`/admin/memberships/${id}`, post(data, 'PATCH')),
  notificationSettings: () => api<any>('/admin/notification-settings'),
  moduleStatus: () => api<any>('/modules'),
  modules: () => api<any>('/admin/modules'),
  saveModules: (features: Record<string, boolean>) => api<any>('/admin/modules', post({ features }, 'PUT')),
  saveRule: (data: any) => api('/admin/notification-rules', post(data, 'PUT')),
  saveIntegration: (provider: string, data: any) => api(`/admin/integrations/${provider}`, post(data, 'PUT')),
  linkBot: (platform: string) => api<any>('/bots/link', post({ platform })),
  uploadAttachment: (file: File) => { const body = new FormData(); body.append('file', file); return api<any>('/attachments', { method: 'POST', body }); },
  deleteDraftAttachment: (id:string) => api<any>(`/attachments/${id}`,{method:'DELETE'}),
};
