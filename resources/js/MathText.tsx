import { Fragment, ReactNode, useMemo } from 'react';
import katex from 'katex';
import 'katex/dist/katex.min.css';

type Props = { children?: string; className?: string };
const formulaPattern = /\\\((.+?)\\\)|\\\[([\s\S]+?)\\\]/g;

export default function MathText({ children = '', className }: Props) {
  const parts = useMemo<ReactNode[]>(() => {
    const result: ReactNode[] = [];
    let last = 0;
    let match: RegExpExecArray | null;
    formulaPattern.lastIndex = 0;
    while ((match = formulaPattern.exec(children)) !== null) {
      if (match.index > last) result.push(children.slice(last, match.index));
      const displayMode = match[2] !== undefined;
      const expression = displayMode ? match[2] : match[1];
      let html: string;
      try {
        html = katex.renderToString(expression, { displayMode, throwOnError: false, trust: false, strict: 'error', output: 'htmlAndMathml' });
      } catch {
        result.push(match[0]);
        last = match.index + match[0].length;
        continue;
      }
      result.push(<span className={displayMode ? 'math-block' : 'math-inline'} key={`math-${match.index}`} dangerouslySetInnerHTML={{ __html: html }} />);
      last = match.index + match[0].length;
    }
    if (last < children.length) result.push(children.slice(last));
    return result;
  }, [children]);
  return <span className={className}>{parts.map((part, index) => <Fragment key={index}>{part}</Fragment>)}</span>;
}
