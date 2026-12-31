import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import './app.css';
import App from './App';
import CustomizationTools from './CustomizationTools';
import { applyFontTheme } from './fontTheme';
import { refreshCustomization } from './customizationClient';
import { startTextObserver } from './customizationRuntime';

void applyFontTheme().finally(() => { void refreshCustomization(); });

const root = document.getElementById('root');
if (!root) throw new Error('Missing #root mount point');
createRoot(root).render(<StrictMode><><App /><CustomizationTools /></></StrictMode>);
startTextObserver();
window.addEventListener('schoolyar:customization-context-changed', () => { void refreshCustomization(); });
